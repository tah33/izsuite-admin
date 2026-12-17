<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\AppDependency;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\CustomerGroup;
use App\Models\User\Location;
use App\Models\User\LoyaltyProgramme;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase F1a: loyalty programmes (21.20, 21.22) drafted, checked,
 * made active, paused, resumed, ended - by hand, or by the scheduler after
 * their last day in their business's own today - archived and deleted;
 * under the permissions and the user's locations; Loyalty needing Sales
 * Lite.
 */
class LoyaltyProgrammesTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const PROGRAMMES = '/api/v1/loyalty/programmes';

    private User $user;

    private Workspace $business;

    private Location $dhaka;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->offerSalesLite();
        $loyalty = Application::create(['app_key' => 'loyalty', 'name' => 'Loyalty', 'family_key' => 'loyalty', 'edition' => 'full', 'category_id' => Application::sole()->category_id, 'sort_order' => 70, 'is_active' => true, 'status' => 'available']);
        $loyalty->packages()->attach(Package::pluck('id'));
        AppDependency::create(['app_id' => $loyalty->id, 'requires_family' => 'sales', 'min_edition' => 'lite']);

        $this->travelTo(Carbon::parse('2026-11-20 06:00:00', 'UTC'));
        $this->user     = $this->signIn(User::factory()->create(['first_name' => 'Nadia', 'last_name' => 'Karim']));
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD', 'brands_enabled' => true])->save();
        $this->business->businessSetting()->create([
            'user_id' => $this->user->id, 'business_name' => 'Main Business', 'language' => 'en', 'country' => 'BD', 'state' => 'Dhaka', 'email' => 'hello@main.test',
            'city'    => 'Dhaka', 'zip_code' => '1207', 'address_line_1' => 'Road 1', 'timezone' => 'Asia/Dhaka', 'stock_accounting_method' => 'fifo',
        ]);
        $this->dhaka = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka Shop', 'code' => 'DHK']);
    }

    /** Sales Lite, then Loyalty, turned on. */
    private function turnOn(): void
    {
        $this->postJson('/api/v1/apps/sales_lite/activate')->assertOk();
        $this->postJson('/api/v1/apps/loyalty/activate')->assertOk();
    }

    /** A member of the business with a role of $permissions, at $locations - every one for null. */
    private function member(array $permissions, ?array $locations = null): User
    {
        $user   = User::factory()->create();
        $role   = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => $permissions]);
        $member = $this->business->members()->create([
            'user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id,
            'location_access' => $locations === null ? WorkspaceMember::ALL_LOCATIONS : WorkspaceMember::SELECTED_LOCATIONS,
        ]);
        $member->locations()->sync($locations ?? []);

        return $user;
    }

    /** A draft programme named $name, earning a point for every 10 spent, with $more. */
    private function draft(string $name, array $more = []): int
    {
        return $this->postJson(self::PROGRAMMES, ['name' => $name, 'points_name' => 'Points', 'earn_points' => 1, 'earn_per' => 10, ...$more])->assertCreated()->json('data.id');
    }

    public function test_a_programme_is_drafted_checked_made_active_paused_resumed_ended_and_archived(): void
    {
        $this->turnOn();
        $coffee   = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Coffee', 'unit' => 'Cup', 'sale_price' => '3.00'])->id;
        $card     = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Gift Card', 'unit' => 'Card', 'sale_price' => '25.00'])->id;
        $pastries = $this->postJson('/api/v1/item-categories', ['name' => 'Pastries'])->assertCreated()->json('data.id');
        $house    = $this->postJson('/api/v1/item-brands', ['name' => 'House'])->assertCreated()->json('data.id');
        $regulars = CustomerGroup::query()->create(['workspace_id' => $this->business->id, 'name' => 'Regulars'])->id;
        $other    = User::factory()->create()->workspaces()->create(['name' => 'Other Business']);
        $theirs   = CustomerGroup::query()->create(['workspace_id' => $other->id, 'name' => 'Theirs'])->id;
        $foreign  = $other->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Their Tea', 'unit' => 'Cup', 'sale_price' => '2.00'])->id;

        // What it is made from: the sales channels whose apps are on - Sales alone here.
        $this->getJson(self::PROGRAMMES.'/options')->assertOk()
            ->assertJsonPath('data.locations', [['id' => $this->dhaka->id, 'name' => 'Dhaka Shop']])->assertJsonPath('data.every_location', true)
            ->assertJsonPath('data.groups', [['id' => $regulars, 'name' => 'Regulars']])->assertJsonPath('data.channels', [['value' => 'sales', 'label' => 'Sales']])
            ->assertJsonPath('data.categories', [['id' => $pastries, 'name' => 'Pastries']])->assertJsonPath('data.brands', [['id' => $house, 'name' => 'House']])
            ->assertJsonMissingPath('data.currency');

        // What is refused, and why.
        $new = fn (array $more) => $this->postJson(self::PROGRAMMES, ['name' => 'Rewards Club', 'points_name' => 'Stars', ...$more]);
        $this->postJson(self::PROGRAMMES, [])->assertUnprocessable()->assertJsonValidationErrors(['name' => 'Give the programme a name.', 'points_name' => 'Say what its points are called.']);
        $new(['earn_points' => 1])->assertUnprocessable()->assertJsonValidationErrors(['earn_per' => 'Say how much is spent for those points.']);
        $new(['channels' => ['pos']])->assertUnprocessable()->assertJsonValidationErrors(['channels' => 'Point of Sale needs its app: turn it on in the Apps Center first.']);
        $new(['starts_on' => '2026-12-10', 'ends_on' => '2026-12-01'])->assertUnprocessable()->assertJsonValidationErrors(['ends_on' => 'Choose a last day on or after its first.']);
        $new(['all_customers' => false, 'group_ids' => [$theirs]])->assertUnprocessable()->assertJsonValidationErrors(['group_ids' => "Choose among the business's customer groups."]);
        $new(['all_customers' => false])->assertUnprocessable()->assertJsonValidationErrors(['group_ids' => 'Choose its customer groups, or every customer.']);
        $new(['rules' => [['kind' => 'item', 'points' => 5], ['kind' => 'quantity', 'min_quantity' => 1, 'points' => 5]]])->assertUnprocessable()
            ->assertJsonValidationErrors(['rules.0.item_id' => 'Choose its item.', 'rules.1.min_quantity' => 'Choose 2 units or more.']);
        $new(['rules' => [['kind' => 'joining', 'points' => 50], ['kind' => 'joining', 'points' => 20]]])->assertUnprocessable()
            ->assertJsonValidationErrors(['rules.1.kind' => 'It has a joining rule already.']);
        $new(['rules' => [['kind' => 'item', 'item_id' => $coffee, 'points' => 5], ['kind' => 'item', 'item_id' => $coffee, 'points' => 2]]])->assertUnprocessable()
            ->assertJsonValidationErrors(['rules.1.kind' => 'It has a rule for this item already.']);
        $new(['rules' => [['kind' => 'item', 'item_id' => $foreign, 'points' => 5]]])->assertUnprocessable()->assertJsonValidationErrors(['rules' => "Choose among the business's items."]);
        $new(['exclusions' => [['item_id' => $card, 'item_brand_id' => $house]]])->assertUnprocessable()->assertJsonValidationErrors(['exclusions.0' => 'Choose an item, a category or a brand.']);

        // A draft: for every location, every customer and Sales - its rules and exclusions with what they name, the same exclusion twice kept once.
        $id = $new([
            'earn_points' => 1, 'earn_per' => 10, 'return_days' => 14, 'expiry_months' => 12, 'terms' => '  Points are personal.  ',
            'rules'       => [
                ['kind' => 'item', 'item_id' => $coffee, 'points' => 5], ['kind' => 'category', 'item_category_id' => $pastries, 'points' => 2],
                ['kind' => 'quantity', 'min_quantity' => 3, 'points' => 10], ['kind' => 'joining', 'points' => 50], ['kind' => 'birthday', 'points' => 100],
            ],
            'exclusions'  => [['item_id' => $card], ['item_brand_id' => $house], ['item_id' => $card]],
        ])->assertCreated()->assertJsonPath('message', 'Loyalty programme added, as a draft.')
            ->assertJsonPath('data.status', 'draft')->assertJsonPath('data.all_locations', true)->assertJsonPath('data.channels', ['sales'])->assertJsonPath('data.all_customers', true)
            ->assertJsonPath('data.earn_per', '10.00')->assertJsonPath('data.exclude_tax', true)->assertJsonPath('data.terms', 'Points are personal.')
            ->assertJsonPath('data.rules.0.subject', 'Coffee')->assertJsonPath('data.rules.1.subject', 'Pastries')->assertJsonPath('data.rules.2.min_quantity', 3)
            ->assertJsonPath('data.rules.3.subject', null)->assertJsonPath('data.exclusions.0.subject', 'Gift Card')->assertJsonPath('data.exclusions.1.subject', 'House')
            ->assertJsonCount(5, 'data.rules')->assertJsonCount(2, 'data.exclusions')->assertJsonPath('data.created_by', 'Nadia Karim')->json('data.id');

        // Made active only with its first day; changed - for some customer groups, earning on the price before discounts.
        $this->postJson(self::PROGRAMMES."/{$id}/activate")->assertUnprocessable()->assertJsonValidationErrors(['starts_on' => 'Choose the day it starts.']);
        $this->putJson(self::PROGRAMMES."/{$id}", ['starts_on' => '2026-11-01', 'all_customers' => false, 'group_ids' => [$regulars], 'exclude_discounts' => false])->assertOk()
            ->assertJsonPath('message', 'Loyalty programme saved.')->assertJsonPath('data.group_ids', [$regulars])->assertJsonPath('data.groups', ['Regulars'])
            ->assertJsonPath('data.exclude_discounts', false)->assertJsonCount(5, 'data.rules');
        $this->postJson(self::PROGRAMMES."/{$id}/activate")->assertOk()->assertJsonPath('message', 'Loyalty programme active: it issues points from its first day.')
            ->assertJsonPath('data.status', 'active')->assertJsonPath('data.activated_at', now()->toIso8601String());

        // Active, it stays able to issue points; kept, not deleted; paused, resumed, ended - then kept as it was - and archived.
        $this->putJson(self::PROGRAMMES."/{$id}", ['earn_points' => null, 'earn_per' => null, 'rules' => []])->assertUnprocessable()
            ->assertJsonValidationErrors(['earn_points' => 'Say how its points are earned: for spending, or by a rule.']);
        $this->putJson(self::PROGRAMMES."/{$id}", ['ends_on' => '2026-11-19'])->assertUnprocessable()->assertJsonValidationErrors(['ends_on' => 'Its last day has passed: choose a later one, or none.']);
        $this->assertSame(5, LoyaltyProgramme::find($id)->rules()->count());
        $this->deleteJson(self::PROGRAMMES."/{$id}")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'It was active: it is kept, with its history. End it, then archive it.']);
        $this->postJson(self::PROGRAMMES."/{$id}/archive")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'End it first: only an ended programme is archived.']);
        $this->postJson(self::PROGRAMMES."/{$id}/pause")->assertOk()->assertJsonPath('data.status', 'paused');
        $this->postJson(self::PROGRAMMES."/{$id}/pause")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'Only an active programme is paused.']);
        $this->postJson(self::PROGRAMMES."/{$id}/resume")->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.paused_at', null);
        $this->postJson(self::PROGRAMMES."/{$id}/end")->assertOk()->assertJsonPath('message', 'Loyalty programme ended: it issues no more points.')->assertJsonPath('data.status', 'ended');
        $this->putJson(self::PROGRAMMES."/{$id}", ['name' => 'Renamed'])->assertUnprocessable()->assertJsonValidationErrors(['status' => 'It is ended: it is kept as it was.']);
        $this->postJson(self::PROGRAMMES."/{$id}/archive")->assertOk()->assertJsonPath('data.status', 'archived');

        // A draft never active is deleted; the list leaves the archived out unless asked for them.
        $draft = $this->draft('Spring Club');
        $this->getJson(self::PROGRAMMES)->assertOk()->assertJsonPath('data.0.name', 'Spring Club')->assertJsonPath('data.0.all_locations', true)->assertJsonCount(1, 'data');
        $this->getJson(self::PROGRAMMES.'?status=archived')->assertOk()->assertJsonPath('data.0.name', 'Rewards Club')->assertJsonPath('data.0.updated_by', 'Nadia Karim')->assertJsonCount(1, 'data');
        $this->deleteJson(self::PROGRAMMES."/{$draft}")->assertOk()->assertJsonPath('message', 'Loyalty programme deleted.');
        $this->getJson(self::PROGRAMMES."/{$draft}")->assertNotFound()->assertJsonPath('message', 'Loyalty programme not found.');

        $this->assertSame([
            'Added loyalty programme Rewards Club',
            'Changed loyalty programme Rewards Club',
            'Made loyalty programme Rewards Club active, from 1 Nov 2026',
            'Paused loyalty programme Rewards Club: it issues no points until it is resumed',
            'Resumed loyalty programme Rewards Club',
            'Ended loyalty programme Rewards Club: it issues no more points',
            'Archived loyalty programme Rewards Club',
            'Added loyalty programme Spring Club',
            'Deleted loyalty programme Spring Club',
        ], ActivityLog::query()->where('model_type', LoyaltyProgramme::class)->orderBy('id')->pluck('description')->all());
    }

    public function test_the_scheduler_ends_programmes_whose_last_day_passed_in_their_business_today(): void
    {
        $this->turnOn();
        $active = $this->draft('Autumn Club', ['starts_on' => '2026-11-01', 'ends_on' => '2026-11-20']);
        $paused = $this->draft('Winter Club', ['starts_on' => '2026-11-01', 'ends_on' => '2026-11-20']);
        $later  = $this->draft('Year Club', ['starts_on' => '2026-11-01', 'ends_on' => '2026-11-21']);
        $draft  = $this->draft('Draft Club', ['starts_on' => '2026-11-01', 'ends_on' => '2026-11-20']);

        foreach ([$active, $paused, $later] as $id) {
            $this->postJson(self::PROGRAMMES."/{$id}/activate")->assertOk();
        }

        $this->postJson(self::PROGRAMMES."/{$paused}/pause")->assertOk();

        // 23:00 on its last day in Dhaka: not yet.
        $this->travelTo(Carbon::parse('2026-11-20 17:00:00', 'UTC'));
        $this->artisan('loyalty:end-programmes')->expectsOutput('Ended 0 loyalty programmes.')->assertSuccessful();

        // Past midnight in Dhaka: the active and the paused end; the draft, and the one a day longer, stay as they were.
        $this->travelTo(Carbon::parse('2026-11-20 18:30:00', 'UTC'));
        $this->artisan('loyalty:end-programmes')->expectsOutput('Ended 2 loyalty programmes.')->assertSuccessful();
        $this->artisan('loyalty:end-programmes')->expectsOutput('Ended 0 loyalty programmes.')->assertSuccessful();

        $this->assertSame(['ended', 'ended', 'active', 'draft'], array_map(fn (int $id) => LoyaltyProgramme::find($id)->status, [$active, $paused, $later, $draft]));
        $this->assertNotNull(LoyaltyProgramme::find($active)->ended_at);
        $this->assertContains('Ended loyalty programme Autumn Club: its last day, 20 Nov 2026, had passed', ActivityLog::query()->pluck('description')->all());
        $this->assertSame('scheduler', ActivityLog::query()->where('description', 'like', 'Ended loyalty programme Winter Club%')->sole()->properties['source'] ?? null);
    }

    public function test_programmes_follow_the_permissions_and_the_users_locations(): void
    {
        $this->turnOn();
        $chittagong = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Chittagong Shop', 'code' => 'CTG']);
        $everywhere = $this->draft('Everywhere Club');
        $dhakaOnly  = $this->draft('Dhaka Club', ['all_locations' => false, 'location_ids' => [$this->dhaka->id]]);
        $ctgOnly    = $this->draft('Chittagong Club', ['all_locations' => false, 'location_ids' => [$chittagong->id]]);

        // Without View Loyalty, none; with it alone, seen but not changed.
        Sanctum::actingAs($this->member(['sales.documents.view']));
        $this->getJson(self::PROGRAMMES)->assertForbidden();
        Sanctum::actingAs($this->member(['loyalty.loyalty.view']));
        $this->getJson(self::PROGRAMMES)->assertOk()->assertJsonCount(3, 'data');
        $this->getJson(self::PROGRAMMES."/{$ctgOnly}")->assertOk();
        $this->postJson(self::PROGRAMMES, ['name' => 'Mine', 'points_name' => 'Points'])->assertForbidden();
        $this->postJson(self::PROGRAMMES."/{$dhakaOnly}/activate")->assertForbidden();

        // At Dhaka alone: those for every location or Dhaka seen, Chittagong's not; only Dhaka's changed; a new one is Dhaka's.
        Sanctum::actingAs($this->member(['loyalty.loyalty.view', 'loyalty.programmes.manage'], [$this->dhaka->id]));
        $this->getJson(self::PROGRAMMES.'/options')->assertOk()->assertJsonPath('data.every_location', false)->assertJsonPath('data.locations', [['id' => $this->dhaka->id, 'name' => 'Dhaka Shop']]);
        $this->assertSame(['Dhaka Club', 'Everywhere Club'], array_column($this->getJson(self::PROGRAMMES)->assertOk()->json('data'), 'name'));
        $this->getJson(self::PROGRAMMES."/{$ctgOnly}")->assertNotFound();
        $this->putJson(self::PROGRAMMES."/{$everywhere}", ['name' => 'Renamed'])->assertUnprocessable()
            ->assertJsonValidationErrors(['status' => 'It is for every location: it is changed by those who may use every one.']);
        $this->putJson(self::PROGRAMMES."/{$dhakaOnly}", ['all_locations' => true])->assertUnprocessable()
            ->assertJsonValidationErrors(['all_locations' => 'Choose some of your locations: a programme for every location is for those who may use every one.']);
        $this->putJson(self::PROGRAMMES."/{$dhakaOnly}", ['location_ids' => [$this->dhaka->id, $chittagong->id]])->assertUnprocessable()
            ->assertJsonValidationErrors(['location_ids' => 'Choose among your locations that are switched on.']);
        $this->putJson(self::PROGRAMMES."/{$dhakaOnly}", ['name' => 'Dhaka Rewards'])->assertOk()->assertJsonPath('data.name', 'Dhaka Rewards');
        $this->postJson(self::PROGRAMMES, ['name' => 'Mine', 'points_name' => 'Points'])->assertCreated()
            ->assertJsonPath('data.all_locations', false)->assertJsonPath('data.location_ids', [$this->dhaka->id])->assertJsonPath('data.locations', ['Dhaka Shop']);

        // A programme for Dhaka and Chittagong is changed by one who uses them both.
        Sanctum::actingAs($this->user);
        $both = $this->draft('Both Club', ['all_locations' => false, 'location_ids' => [$this->dhaka->id, $chittagong->id]]);
        Sanctum::actingAs($this->member(['loyalty.loyalty.view', 'loyalty.programmes.manage'], [$this->dhaka->id]));
        $this->deleteJson(self::PROGRAMMES."/{$both}")->assertUnprocessable()
            ->assertJsonValidationErrors(['status' => 'It is also for locations you do not use: it is changed by those who use them all.']);
    }

    public function test_loyalty_needs_sales_lite_and_its_programmes_need_it_on(): void
    {
        $this->getJson(self::PROGRAMMES)->assertForbidden()->assertJsonPath('message', 'This app is not turned on for your business.');
        $this->postJson('/api/v1/apps/sales_lite/deactivate')->assertOk();
        $this->postJson('/api/v1/apps/loyalty/activate')->assertUnprocessable()->assertJsonPath('message', 'Turn on first: Sales Lite.');

        $this->turnOn();
        $this->getJson(self::PROGRAMMES)->assertOk()->assertJsonPath('pagination.total', 0);
    }
}
