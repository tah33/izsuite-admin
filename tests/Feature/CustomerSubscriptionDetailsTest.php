<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\CustomerSubscription;
use App\Models\User\Item;
use App\Models\User\Location;
use App\Models\User\SalesTeam;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceFile;
use App\Models\User\WorkspaceMember;
use App\Repositories\User\SalesTeamRepository;
use App\Services\Shared\BusinessCalendar;
use App\Support\Permissions;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 20 Phase B2: a subscription's other fields (section 20.9) - its
 * discount, a percentage or an amount off each period's charges that take
 * one, given under Manage Pricing; its salesperson and sales team; its own
 * billing address; its attachments - and an active subscription's details
 * changed under Edit Active Subscriptions, its terms as activated.
 */
class CustomerSubscriptionDetailsTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const SUBSCRIPTIONS = '/api/v1/subscriptions/subscriptions';

    private const PLANS = '/api/v1/subscriptions/plans';

    private User $user;

    private Workspace $business;

    private Location $dhaka;

    private Contact $karim;

    private Item $support;

    private Item $seat;

    /** Gold: 2 support hours at $50.00 (taking no discount) and 5 seats at $10.00 each; its add-ons Onboarding once and Extra Support at $20.00 an hour. */
    private array $gold;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->seed(RoleSeeder::class);

        $this->offerSalesLite();
        $subscriptions = Application::create(['app_key' => 'subscriptions', 'name' => 'Subscriptions', 'family_key' => 'subscriptions', 'edition' => 'full', 'category_id' => Application::sole()->category_id, 'sort_order' => 50, 'is_active' => true, 'status' => 'available']);
        $subscriptions->packages()->attach(Package::pluck('id'));

        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD'])->save();
        $this->business->package()->associate(Package::where('key', 'premium')->sole())->save();

        $this->dhaka   = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK']);
        $this->karim   = $this->business->contacts()->create(['name' => 'Karim Rahman', 'role' => 'customer']);
        $this->support = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Support Hours', 'unit' => 'Hour', 'sale_price' => '50.00']);
        $this->seat    = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Cloud Seat', 'unit' => 'Seat', 'sale_price' => '10.00']);
        $onboarding    = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Onboarding', 'unit' => 'Session', 'sale_price' => '150.00']);

        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();

        $this->gold = $this->postJson(self::PLANS, [
            'code' => 'GOLD', 'name' => 'Gold', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active',
            'lines'  => [
                ['item_id' => $this->support->id, 'billing_model' => 'fixed', 'quantity' => '2', 'unit_price' => '50', 'discountable' => false],
                ['item_id' => $this->seat->id, 'billing_model' => 'per_unit', 'quantity' => '5', 'unit_price' => '10'],
            ],
            'addons' => [
                ['item_id' => $onboarding->id, 'billing_model' => 'one_time', 'quantity' => '1', 'unit_price' => '150'],
                ['item_id' => $this->support->id, 'description' => 'Extra Support', 'billing_model' => 'per_unit', 'quantity' => '1', 'unit_price' => '20'],
            ],
        ])->assertCreated()->json('data');
    }

    /** A member whose role holds $permissions, and what they need. */
    private function member(array $permissions): User
    {
        $user = User::factory()->create();
        $role = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => Permissions::expand($permissions)]);
        $this->business->members()->create(['user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);

        return $user;
    }

    /** Karim on Gold at Dhaka from today: 8 seats, both add-ons (2 hours of Extra Support) - a draft, unless $fields say otherwise. */
    private function subscribe(array $fields = []): TestResponse
    {
        return $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => $this->karim->id, 'customer_plan_id' => $this->gold['id'], 'plan_version' => 1, 'location_id' => $this->dhaka->id,
            'start_date' => app(BusinessCalendar::class)->today($this->business)->toDateString(),
            'lines'      => [['quantity' => null], ['quantity' => '8']],
            'addons'     => [['index' => 0], ['index' => 1, 'quantity' => '2']],
            'invoice_method' => 'draft',
            ...$fields,
        ]);
    }

    private function details(array $fields = []): array
    {
        return ['invoice_method' => 'issue', 'payment_terms' => 10, 'customer_reference' => 'PO-9', 'notes' => 'Bill the head office.', ...$fields];
    }

    /** Its billing address kept with its parts the other way round, as MySQL reads a JSON column back with its keys in an order of its own. */
    private function readInAnotherOrder(int $id): void
    {
        $subscription = CustomerSubscription::query()->findOrFail($id);
        $subscription->update(['billing_address' => array_reverse($subscription->billing_address, true)]);

        $this->assertSame('country', array_key_first($subscription->fresh()->billing_address));
    }

    public function test_a_discount_comes_off_each_periods_charges_that_take_one(): void
    {
        // $100.00 of support taking none, 8 seats ($80.00) and 2 hours of Extra Support ($40.00) taking it - Onboarding once, aside.
        $this->subscribe(['discount_type' => 'percent', 'discount_value' => '10'])->assertCreated()
            ->assertJsonPath('data.discount_type', 'percent')
            ->assertJsonPath('data.discount_value', '10.00')
            ->assertJsonPath('data.discount_amount', '12.00')
            ->assertJsonPath('data.amount', '208.00');
        $this->subscribe(['discount_type' => 'amount', 'discount_value' => '50'])->assertCreated()
            ->assertJsonPath('data.discount_amount', '50.00')
            ->assertJsonPath('data.amount', '170.00');
        $this->getJson(self::SUBSCRIPTIONS)->assertOk()->assertJsonPath('data.*.amount', ['170.00', '208.00']);

        $this->subscribe(['discount_type' => 'amount', 'discount_value' => '120.01'])->assertUnprocessable()
            ->assertJsonValidationErrors(['discount_value' => 'More than what takes a discount comes to (USD 120.00).']);
        $this->subscribe(['discount_type' => 'percent', 'discount_value' => '101'])->assertUnprocessable()->assertJsonValidationErrors(['discount_value' => 'A percentage is 100 at most.']);
        $this->subscribe(['discount_type' => 'percent'])->assertUnprocessable()->assertJsonValidationErrors(['discount_value']);
        $this->subscribe(['discount_type' => 'fraction', 'discount_value' => '5'])->assertUnprocessable()->assertJsonValidationErrors(['discount_type']);
        $this->subscribe(['discount_type' => 'percent', 'discount_value' => '5', 'lines' => [['quantity' => null], ['quantity' => '8']], 'addons' => []])->assertCreated()
            ->assertJsonPath('data.discount_amount', '4.00');

        // Nothing taking a discount, none is given.
        $plain = $this->postJson(self::PLANS, [
            'code' => 'PLAIN', 'name' => 'Plain', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active',
            'lines' => [['item_id' => $this->support->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '30', 'discountable' => false]],
        ])->json('data');
        $this->subscribe(['customer_plan_id' => $plain['id'], 'lines' => [['quantity' => null]], 'addons' => [], 'discount_type' => 'percent', 'discount_value' => '5'])->assertUnprocessable()
            ->assertJsonValidationErrors(['discount_value' => 'Nothing on it takes a discount.']);

        // Without Manage Pricing: none on a new draft, a draft's own kept, whatever is sent.
        $sub = $this->subscribe(['discount_type' => 'percent', 'discount_value' => '10'])->json('data');
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.create']));
        $this->subscribe(['discount_type' => 'percent', 'discount_value' => '50'])->assertCreated()->assertJsonPath('data.discount_type', null)->assertJsonPath('data.discount_amount', '0.00');
        $this->putJson(self::SUBSCRIPTIONS."/{$sub['id']}", [
            'contact_id' => $this->karim->id, 'customer_plan_id' => $this->gold['id'], 'plan_version' => 1, 'location_id' => $this->dhaka->id, 'start_date' => $sub['start_date'],
            'lines' => [['quantity' => null], ['quantity' => '3']], 'addons' => [], 'invoice_method' => 'draft', 'discount_type' => null,
        ])->assertOk()
            ->assertJsonPath('data.discount_type', 'percent')
            ->assertJsonPath('data.discount_amount', '3.00')
            ->assertJsonPath('data.amount', '127.00');
    }

    public function test_its_salesperson_team_and_billing_address(): void
    {
        $ana    = $this->member(['subscriptions.subscriptions.view']);
        $north  = SalesTeam::create(['workspace_id' => $this->business->id, 'name' => 'North']);
        $theirs = SalesTeam::create(['workspace_id' => $this->businessOf(User::factory()->create())->id, 'name' => 'Theirs']);

        $this->getJson(self::SUBSCRIPTIONS.'/options')->assertOk()
            ->assertJsonPath('data.teams', [['id' => $north->id, 'name' => 'North']])
            ->assertJsonFragment(['id' => $ana->id, 'name' => $ana->name]);

        $people = ['salesperson_id' => $ana->id, 'sales_team_id' => $north->id];
        $draft  = $this->subscribe([
            ...$people, 'billing_address' => ['line1' => ' Level 4, Gulshan Avenue ', 'line2' => '', 'city' => 'Dhaka', 'country' => 'BD'],
        ])->assertCreated()
            ->assertJsonPath('data.salesperson', ['id' => $ana->id, 'name' => $ana->name])
            ->assertJsonPath('data.sales_team', ['id' => $north->id, 'name' => 'North'])
            ->assertJsonPath('data.billing_address', ['line1' => 'Level 4, Gulshan Avenue', 'line2' => null, 'city' => 'Dhaka', 'state' => null, 'postal_code' => null, 'country' => 'BD'])
            ->json('data');

        // MySQL reads a JSON column back with its keys in an order of its own: the draft saved again with the same address logs no change to it.
        $save = fn (string $seats, string $city) => $this->putJson(self::SUBSCRIPTIONS."/{$draft['id']}", [
            'contact_id' => $this->karim->id, 'customer_plan_id' => $this->gold['id'], 'plan_version' => 1, 'location_id' => $this->dhaka->id, 'start_date' => $draft['start_date'],
            'lines' => [['quantity' => null], ['quantity' => $seats]], 'addons' => [], 'invoice_method' => 'draft', ...$people,
            'billing_address' => ['line1' => 'Level 4, Gulshan Avenue', 'city' => $city, 'country' => 'BD'],
        ])->assertOk();
        $this->readInAnotherOrder($draft['id']);
        $save('3', 'Dhaka')->assertJsonPath('data.billing_address.line1', 'Level 4, Gulshan Avenue');
        $log = ActivityLog::query()->where('description', 'like', "Updated subscription {$draft['number']} %")->sole();
        $this->assertContains('amount', array_column($log->properties['changes'], 'setting'));
        $this->assertNotContains('billing_address', array_column($log->properties['changes'], 'setting'));

        // Changed, it is logged in words.
        $save('3', 'Chattogram');
        $log = ActivityLog::query()->where('description', 'like', "Updated subscription {$draft['number']} %")->latest('id')->first();
        $this->assertSame([['setting' => 'billing_address', 'from' => 'Level 4, Gulshan Avenue, Dhaka, Bangladesh', 'to' => 'Level 4, Gulshan Avenue, Chattogram, Bangladesh']], $log->properties['changes']);

        // An address with nothing in it is none: the customer's.
        $this->subscribe(['billing_address' => ['line1' => '', 'city' => '']])->assertCreated()->assertJsonPath('data.billing_address', null)->assertJsonPath('data.salesperson', null);

        $this->subscribe(['salesperson_id' => User::factory()->create()->id])->assertUnprocessable()->assertJsonValidationErrors(['salesperson_id' => 'Choose a member of this business.']);
        $this->subscribe(['sales_team_id' => $theirs->id])->assertUnprocessable()->assertJsonValidationErrors(['sales_team_id' => 'Choose one of the business\'s sales teams.']);
        $this->subscribe(['billing_address' => ['country' => 'XX']])->assertUnprocessable()->assertJsonValidationErrors(['billing_address.country']);

        // A team a subscription names stays: switched off instead.
        $this->assertTrue(app(SalesTeamRepository::class)->isUsed($north));
    }

    public function test_an_active_subscriptions_details_are_changed_under_edit_active_subscriptions(): void
    {
        $ana    = $this->member(['subscriptions.subscriptions.view']);
        $active = $this->subscribe(['status' => 'active', 'agreed' => true, 'discount_type' => 'amount', 'discount_value' => '20'])->json('data');
        $draft  = $this->subscribe()->json('data');

        $this->putJson(self::SUBSCRIPTIONS."/{$active['id']}/details", $this->details(['salesperson_id' => $ana->id, 'billing_address' => ['line1' => 'House 7', 'country' => 'BD']]))->assertOk()
            ->assertJsonPath('message', "Subscription {$active['number']}'s details saved.")
            ->assertJsonPath('data.invoice_method', 'issue')
            ->assertJsonPath('data.payment_terms', 10)
            ->assertJsonPath('data.customer_reference', 'PO-9')
            ->assertJsonPath('data.notes', 'Bill the head office.')
            ->assertJsonPath('data.salesperson.id', $ana->id)
            ->assertJsonPath('data.billing_address.line1', 'House 7')
            // Its terms as activated.
            ->assertJsonPath('data.amount', '200.00')
            ->assertJsonPath('data.discount_amount', '20.00')
            ->assertJsonPath('data.lines.*.quantity', ['2.000', '8.000']);
        $log = ActivityLog::query()->where('description', "Updated the details of subscription {$active['number']} for Karim Rahman on Gold (GOLD)")->sole();
        $this->assertEqualsCanonicalizing(['invoice_method', 'payment_terms', 'customer_reference', 'notes', 'salesperson_id', 'billing_address'], array_column($log->properties['changes'], 'setting'));
        // An address in words, as an online order's: its parts in order, its country by name.
        $this->assertContains(['setting' => 'billing_address', 'from' => null, 'to' => 'House 7, Bangladesh'], $log->properties['changes']);

        // Saved again unchanged - its address read back in another order, as MySQL does - nothing logged.
        $this->readInAnotherOrder($active['id']);
        $this->putJson(self::SUBSCRIPTIONS."/{$active['id']}/details", $this->details(['salesperson_id' => $ana->id, 'billing_address' => ['line1' => 'House 7', 'country' => 'BD']]))->assertOk();
        $this->assertSame(1, ActivityLog::query()->where('description', 'like', 'Updated the details of subscription%')->count());
        // Nor LogApiWriteActivity's generic entry for the request.
        $this->assertFalse(ActivityLog::query()->where('description', 'like', 'PUT %/details completed%')->exists());

        $this->putJson(self::SUBSCRIPTIONS."/{$draft['id']}/details", $this->details())->assertStatus(409)->assertJsonPath('message', "{$draft['number']} is a draft: change it in its form.");
        $this->putJson(self::SUBSCRIPTIONS."/{$active['id']}/details", $this->details(['invoice_method' => 'charge']))->assertUnprocessable()->assertJsonValidationErrors(['invoice_method']);

        Sanctum::actingAs($this->member(['subscriptions.subscriptions.create', 'subscriptions.subscriptions.activate']));
        $this->putJson(self::SUBSCRIPTIONS."/{$active['id']}/details", $this->details())->assertForbidden();
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.edit']));
        $this->getJson(self::SUBSCRIPTIONS.'/options')->assertOk();
        $this->putJson(self::SUBSCRIPTIONS."/{$active['id']}/details", $this->details(['notes' => null]))->assertOk()->assertJsonPath('data.notes', null)->assertJsonPath('data.salesperson', null);
    }

    public function test_its_attachments_are_kept_by_whoever_may_change_it(): void
    {
        $draft  = $this->subscribe()->json('data');
        $active = $this->subscribe(['status' => 'active', 'agreed' => true])->json('data');
        $file   = fn () => ['files' => [UploadedFile::fake()->create('order-form.pdf', 20, 'application/pdf')]];

        // A draft's under Create Subscriptions.
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.create']));
        $this->post(self::SUBSCRIPTIONS."/{$draft['id']}/attachments", $file(), ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('message', 'Attachment added.');
        $kept = $this->getJson(self::SUBSCRIPTIONS."/{$draft['id']}/attachments")->assertOk()->assertJsonCount(1, 'data')->json('data.0.id');
        $this->assertTrue(ActivityLog::query()->where('description', "Attached \"order-form.pdf\" to subscription {$draft['number']}")->exists());
        $this->post(self::SUBSCRIPTIONS."/{$active['id']}/attachments", $file(), ['Accept' => 'application/json'])->assertForbidden()
            ->assertJsonPath('message', 'An active subscription\'s files are changed by someone who may edit active subscriptions.');

        // An active one's under Edit Active Subscriptions; anyone who may view it sees them.
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.edit']));
        $this->post(self::SUBSCRIPTIONS."/{$active['id']}/attachments", $file(), ['Accept' => 'application/json'])->assertCreated();
        $this->deleteJson(self::SUBSCRIPTIONS."/{$draft['id']}/attachments/{$kept}")->assertForbidden();
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.view']));
        $this->getJson(self::SUBSCRIPTIONS."/{$active['id']}/attachments")->assertOk()->assertJsonCount(1, 'data');
        $this->post(self::SUBSCRIPTIONS."/{$active['id']}/attachments", $file(), ['Accept' => 'application/json'])->assertForbidden();

        // A draft deleted takes its files with it.
        Sanctum::actingAs($this->user);
        $this->deleteJson(self::SUBSCRIPTIONS."/{$draft['id']}/attachments/{$kept}")->assertOk()->assertJsonPath('message', 'Attachment removed.');
        $this->post(self::SUBSCRIPTIONS."/{$draft['id']}/attachments", $file(), ['Accept' => 'application/json'])->assertCreated();
        $this->deleteJson(self::SUBSCRIPTIONS."/{$draft['id']}")->assertOk();
        $this->assertSame(1, WorkspaceFile::query()->where('attachable_type', CustomerSubscription::class)->count());
    }
}
