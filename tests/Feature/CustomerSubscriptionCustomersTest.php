<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\User\Contact;
use App\Models\User\Location;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use App\Services\Shared\BusinessCalendar;
use App\Support\Permissions;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 20 Phase I2a: a customer's subscriptions on their contact page - the
 * Subscriptions list filtered by customer, what theirs bring each month (MRR,
 * as the Overview counts it), at the user's locations, under View
 * Subscriptions - and a new subscription's form opened for them.
 */
class CustomerSubscriptionCustomersTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const SUBSCRIPTIONS = '/api/v1/subscriptions/subscriptions';

    private User $user;

    private Workspace $business;

    private Location $dhaka;

    private Location $chittagong;

    private Contact $karim;

    private Contact $nadia;

    /** The plans' ids by code. */
    private array $plans = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Mail::fake();

        $this->offerSalesLite();
        $subscriptions = Application::create(['app_key' => 'subscriptions', 'name' => 'Subscriptions', 'family_key' => 'subscriptions', 'edition' => 'full', 'category_id' => Application::sole()->category_id, 'sort_order' => 50, 'is_active' => true, 'status' => 'available']);
        $subscriptions->packages()->attach(Package::pluck('id'));

        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD', 'additional_currencies' => ['GBP']])->save();
        $this->business->package()->associate(Package::where('key', 'premium')->sole())->save();

        $this->dhaka      = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK']);
        $this->chittagong = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Chittagong', 'code' => 'CTG']);
        $this->karim      = $this->business->contacts()->create(['name' => 'Karim Rahman', 'role' => 'customer']);
        $this->nadia      = $this->business->contacts()->create(['name' => 'Nadia Islam', 'role' => 'both']);
        $support          = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Support Hours', 'unit' => 'Each', 'sale_price' => '1.00'])->id;

        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();

        // Gold, 100.00 a month; Weekly, 30.00 a week; Pounds, 50.00 pounds a month - pounds having no rate.
        foreach (['GOLD' => [], 'WEEKLY' => ['interval_unit' => 'week'], 'POUNDS' => ['currency' => 'GBP']] as $code => $fields) {
            $this->plans[$code] = $this->postJson('/api/v1/subscriptions/plans', [
                'code' => $code, 'name' => ucfirst(strtolower($code)), 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active',
                'lines' => [['item_id' => $support, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => ['GOLD' => '100', 'WEEKLY' => '30', 'POUNDS' => '50'][$code]]], ...$fields,
            ])->assertCreated()->json('data.id');
        }
    }

    /** $contact on $code at $location - Dhaka - from today: active, or as $status says. */
    private function subscribe(Contact $contact, string $code, ?Location $location = null, string $status = 'active'): int
    {
        return $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => $contact->id, 'customer_plan_id' => $this->plans[$code], 'plan_version' => 1, 'location_id' => ($location ?? $this->dhaka)->id,
            'start_date' => app(BusinessCalendar::class)->today($this->business)->toDateString(), 'lines' => [['quantity' => null]], 'invoice_method' => 'draft', 'status' => $status, 'agreed' => true,
        ])->assertCreated()->json('data.id');
    }

    /** One who may use the business under $permissions - at $locations (null: every one). */
    private function member(array $permissions, ?array $locations = null): User
    {
        $user   = User::factory()->create();
        $member = $this->business->members()->create([
            'user_id' => $user->id, 'status' => 'active',
            'role_id' => $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => Permissions::expand($permissions)])->id,
            'location_access' => $locations === null ? WorkspaceMember::ALL_LOCATIONS : WorkspaceMember::SELECTED_LOCATIONS,
        ]);
        $member->locations()->sync($locations ?? []);

        return $user;
    }

    public function test_a_customers_subscriptions_and_what_they_bring_each_month_at_the_users_locations(): void
    {
        // Karim: Gold and Weekly at Dhaka, Pounds - no rate - a draft, and Gold at Chittagong; Nadia: Gold.
        $gold    = $this->subscribe($this->karim, 'GOLD');
        $weekly  = $this->subscribe($this->karim, 'WEEKLY');
        $pounds  = $this->subscribe($this->karim, 'POUNDS');
        $draft   = $this->subscribe($this->karim, 'GOLD', null, 'draft');
        $faraway = $this->subscribe($this->karim, 'GOLD', $this->chittagong);
        $this->subscribe($this->nadia, 'GOLD');

        // Theirs alone, newest first, ten to a page as their contact page asks - a draft among them.
        $this->getJson(self::SUBSCRIPTIONS."?contact_id={$this->karim->id}&per_page=10")->assertOk()
            ->assertJsonPath('data.*.id', [$faraway, $draft, $pounds, $weekly, $gold])
            ->assertJsonPath('data.0.customer', 'Karim Rahman')
            ->assertJsonPath('pagination.total', 5);
        $this->getJson(self::SUBSCRIPTIONS."?contact_id={$this->karim->id}&status=draft")->assertOk()->assertJsonPath('data.*.id', [$draft]);

        // Billed now: Gold twice and Weekly - 30.00 a week, 130.00 a month - and Pounds, counted apart. Not the draft.
        $this->getJson("/api/v1/subscriptions/customers/{$this->karim->id}")->assertOk()
            ->assertExactJson(['data' => ['currency' => 'USD', 'mrr' => '330.00', 'unrated' => 1, 'subscriptions' => 4]]);
        $this->getJson("/api/v1/subscriptions/customers/{$this->nadia->id}")->assertOk()->assertJsonPath('data.mrr', '100.00');

        // At Dhaka alone: Chittagong's apart.
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.view'], [$this->dhaka->id]));
        $this->getJson(self::SUBSCRIPTIONS."?contact_id={$this->karim->id}")->assertOk()->assertJsonPath('data.*.id', [$draft, $pounds, $weekly, $gold]);
        $this->getJson("/api/v1/subscriptions/customers/{$this->karim->id}")->assertOk()
            ->assertExactJson(['data' => ['currency' => 'USD', 'mrr' => '230.00', 'unrated' => 1, 'subscriptions' => 3]]);

        // A customer with none; another business's contact, or none, not found; one who may not view subscriptions refused.
        $none = $this->business->contacts()->create(['name' => 'Rafiq Uddin', 'role' => 'customer']);
        $this->getJson("/api/v1/subscriptions/customers/{$none->id}")->assertOk()->assertJsonPath('data', ['currency' => 'USD', 'mrr' => '0.00', 'unrated' => 0, 'subscriptions' => 0]);
        $elsewhere = $this->businessOf(User::factory()->create())->contacts()->create(['name' => 'Elsewhere Ltd', 'role' => 'customer']);
        $this->getJson("/api/v1/subscriptions/customers/{$elsewhere->id}")->assertNotFound();
        $this->getJson('/api/v1/subscriptions/customers/999999')->assertNotFound();

        Sanctum::actingAs($this->member(['contacts.view', 'sales.invoices.view']));
        $this->getJson("/api/v1/subscriptions/customers/{$this->karim->id}")->assertForbidden();
        $this->getJson(self::SUBSCRIPTIONS."?contact_id={$this->karim->id}")->assertForbidden();
    }

    public function test_a_new_subscriptions_form_opened_for_a_customer_starts_with_them_when_one_may_be_theirs(): void
    {
        $options = '/api/v1/subscriptions/subscriptions/options';

        $this->getJson("{$options}?contact_id={$this->karim->id}")->assertOk()->assertJsonPath('data.customer', ['id' => $this->karim->id, 'name' => 'Karim Rahman']);
        // A customer who is a supplier too.
        $this->getJson("{$options}?contact_id={$this->nadia->id}")->assertOk()->assertJsonPath('data.customer.name', 'Nadia Islam');
        $this->getJson($options)->assertOk()->assertJsonPath('data.customer', null);

        // None for a supplier alone, one inactive, one merged into another, or another business's.
        $supplier = $this->business->contacts()->create(['name' => 'Paper Mills', 'role' => 'supplier']);
        $inactive = $this->business->contacts()->create(['name' => 'Old Client', 'role' => 'customer', 'is_active' => false]);
        $merged   = $this->business->contacts()->create(['name' => 'Karim R.', 'role' => 'customer']);
        $merged->forceFill(['merged_into_id' => $this->karim->id])->save();
        $elsewhere = $this->businessOf(User::factory()->create())->contacts()->create(['name' => 'Elsewhere Ltd', 'role' => 'customer']);

        foreach ([$supplier, $inactive, $merged, $elsewhere] as $contact) {
            $this->getJson("{$options}?contact_id={$contact->id}")->assertOk()->assertJsonPath('data.customer', null);
        }

        $this->getJson("{$options}?contact_id=karim")->assertUnprocessable()->assertJsonValidationErrors(['contact_id']);
    }
}
