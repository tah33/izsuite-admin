<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\CustomerPlan;
use App\Models\User\CustomerPlanLine;
use App\Models\User\CustomerPlanVersion;
use App\Models\User\Item;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use App\Support\Permissions;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 20 Phase A1: Customer Subscriptions comes on, with Settings → Customer
 * Subscriptions (section 20.33) and its plans (20.5 to 20.8) - each a code
 * unique in the business, a currency, an interval and timing, and lines of
 * items at a fixed price or per unit, its billing model following from them
 * - Draft, Active, Inactive or Archived, versioned once it has been active,
 * kept under Manage Plans with their prices under Manage Pricing.
 */
class CustomerPlansTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const PLANS = '/api/v1/subscriptions/plans';

    private const SETTINGS = '/api/v1/business-settings/subscriptions';

    private User $user;

    private Workspace $business;

    private Item $support;

    private Item $seat;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);

        $this->offerSalesLite();
        $subscriptions = Application::create(['app_key' => 'subscriptions', 'name' => 'Subscriptions', 'family_key' => 'subscriptions', 'edition' => 'full', 'category_id' => Application::sole()->category_id, 'sort_order' => 50, 'is_active' => true, 'status' => 'available']);
        $subscriptions->packages()->attach(Package::pluck('id'));

        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD', 'additional_currencies' => ['EUR']])->save();
        $this->business->package()->associate(Package::where('key', 'premium')->sole())->save();

        $this->support = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Support Hours', 'unit' => 'Hour', 'sale_price' => '50.00']);
        $this->seat    = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Cloud Seat', 'unit' => 'Seat', 'sale_price' => '10.00']);
    }

    /** A member whose role holds $permissions, and what they need. */
    private function member(array $permissions): User
    {
        $user   = User::factory()->create();
        $role   = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => Permissions::expand($permissions)]);
        $this->business->members()->create(['user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);

        return $user;
    }

    /** Gold Monthly: two support hours at 50 a month, and seats at 10 each, five to start - a draft, unless $fields say otherwise. */
    private function plan(array $fields = []): TestResponse
    {
        return $this->postJson(self::PLANS, [
            'code' => ' gold-m ', 'name' => 'Gold Monthly', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance',
            'lines' => [
                ['item_id' => $this->support->id, 'billing_model' => 'fixed', 'quantity' => '2', 'unit_price' => '50'],
                ['item_id' => $this->seat->id, 'billing_model' => 'per_unit', 'quantity' => '5', 'unit_price' => '10', 'description' => 'Per seat, per month'],
            ],
            ...$fields,
        ]);
    }

    /** $plan's form as saved, to send back with $changes. */
    private function form(array $plan, array $changes = []): array
    {
        return [
            ...collect($plan)->only(['code', 'name', 'description', 'currency', 'interval_count', 'interval_unit', 'timing', 'payment_terms', 'notes'])->all(),
            'lines' => array_map(fn (array $line) => collect($line)->only(['id', 'item_id', 'description', 'billing_model', 'quantity', 'unit_price'])->all(), $plan['lines']),
            ...$changes,
        ];
    }

    public function test_settings_come_with_subscriptions_with_their_defaults_and_are_saved(): void
    {
        // Not there until Subscriptions is on.
        $this->getJson(self::SETTINGS)->assertForbidden();
        $this->getJson(self::PLANS)->assertForbidden();
        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();

        $this->getJson(self::SETTINGS)->assertOk()->assertExactJson(['data' => [
            'subscription_prefix' => 'SUB-', 'default_interval_count' => 1, 'default_interval_unit' => 'month', 'default_timing' => 'advance', 'default_invoice_method' => 'draft',
            'missed_invoices' => 'as_set', 'consolidate_invoices' => false, 'trial_notice_days' => 3, 'default_proration' => 'next_invoice',
            // Phase E3a.
            'plan_change_confirmation' => false,
            // Phase E4a.
            'price_change_notice_days' => 30,
            // Phase E4b.
            'renewal_notice_days' => 30, 'renewal_confirmation' => false,
            // Phase G2a.
            'reminder_days' => [1, 7, 14],
            // Phase G2b.
            'suspend_after_days' => null, 'cancel_after_days' => null,
            // Phase H2a.
            'portal_price_answers' => true, 'portal_renewals' => true,
            // Phase H2b.
            'portal_cancellations' => false,
        ]]);
        $this->getJson(self::PLANS.'/defaults')->assertOk()->assertExactJson(['data' => ['currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'trial_days' => 0, 'trial_auto_convert' => true, 'trial_charges' => 'after', 'proration' => 'next_invoice']]);

        $this->putJson(self::SETTINGS, ['subscription_prefix' => ' mem/ ', 'default_interval_count' => 3, 'default_interval_unit' => 'month', 'default_timing' => 'arrears'])->assertOk()
            ->assertJsonPath('message', 'Customer Subscriptions settings saved.')
            ->assertJsonPath('data.subscription_prefix', 'MEM/')
            ->assertJsonPath('data.default_interval_count', 3);
        // Never saved before, its changes are from the defaults it read as (Phase D2a's check found a first save logged with none).
        $this->assertSame([
            ['setting' => 'subscription_prefix', 'from' => 'SUB-', 'to' => 'MEM/'],
            ['setting' => 'default_interval_count', 'from' => '1', 'to' => '3'],
            ['setting' => 'default_timing', 'from' => 'advance', 'to' => 'arrears'],
        ], ActivityLog::query()->where('description', 'Updated the Customer Subscriptions settings')->sole()->properties['changes']);

        // A new plan starts with them.
        $this->getJson(self::PLANS.'/defaults')->assertOk()->assertExactJson(['data' => ['currency' => 'USD', 'interval_count' => 3, 'interval_unit' => 'month', 'timing' => 'arrears', 'trial_days' => 0, 'trial_auto_convert' => true, 'trial_charges' => 'after', 'proration' => 'next_invoice']]);

        $this->putJson(self::SETTINGS, ['subscription_prefix' => 'SUB #', 'default_interval_count' => 11, 'default_interval_unit' => 'year', 'default_timing' => 'later'])->assertUnprocessable()
            ->assertJsonValidationErrors(['subscription_prefix' => 'Use letters, digits, dashes and slashes.', 'default_interval_count', 'default_timing']);
        $this->putJson(self::SETTINGS, ['subscription_prefix' => 'SUB-', 'default_interval_count' => 2, 'default_interval_unit' => 'fortnight', 'default_timing' => 'advance'])->assertUnprocessable()
            ->assertJsonValidationErrors(['default_interval_unit']);

        // Turned off, they can be read but not changed.
        $this->postJson('/api/v1/apps/subscriptions/deactivate')->assertOk();
        $this->getJson(self::SETTINGS)->assertOk()->assertJsonPath('data.subscription_prefix', 'MEM/');
        $this->putJson(self::SETTINGS, ['subscription_prefix' => 'SUB-', 'default_interval_count' => 1, 'default_interval_unit' => 'month', 'default_timing' => 'advance'])->assertForbidden();
        $this->getJson(self::PLANS)->assertOk();
        $this->plan()->assertForbidden();
    }

    public function test_a_plan_is_made_with_its_lines_and_takes_its_billing_model_from_them(): void
    {
        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();
        $this->getJson(self::PLANS)->assertOk()->assertJsonPath('data', [])->assertJsonPath('pagination.total', 0);

        $gold = $this->plan()->assertCreated()
            ->assertJsonPath('message', 'Plan "Gold Monthly" added as a draft.')
            ->assertJsonPath('data.code', 'GOLD-M')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.billing_model', 'hybrid')
            // 2 × 50 and 5 × 10, a month.
            ->assertJsonPath('data.amount', '150.00')
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.has_been_active', false)
            ->assertJsonPath('data.versions', [])
            ->assertJsonPath('data.lines.1.item_id', $this->seat->id)
            ->assertJsonPath('data.lines.1.item', 'Cloud Seat')
            ->assertJsonPath('data.lines.1.item_active', true)
            ->assertJsonPath('data.lines.1.description', 'Per seat, per month')
            ->assertJsonPath('data.lines.1.billing_model', 'per_unit')
            ->assertJsonPath('data.lines.1.quantity', '5.000')
            ->assertJsonPath('data.lines.1.unit_price', '10.00')
            ->json('data');
        $this->assertTrue(ActivityLog::query()->where('description', 'Added plan "Gold Monthly" (GOLD-M), as a draft')->exists());

        // A code is the business's own, whatever its case.
        $this->plan(['code' => 'Gold-M'])->assertUnprocessable()->assertJsonValidationErrors(['code' => 'Another plan has this code.']);
        $this->plan(['code' => 'gold m'])->assertUnprocessable()->assertJsonValidationErrors(['code' => 'Use letters, digits, dashes, dots and underscores.']);

        // At least one line, of an item the business sells - a new line's active.
        $this->plan(['code' => 'X1', 'lines' => []])->assertUnprocessable()->assertJsonValidationErrors(['lines' => 'Add at least one product or service.']);
        $paper = $this->business->items()->create(['type' => 'physical', 'usage' => 'purchase', 'name' => 'Paper', 'unit' => 'Ream']);
        $this->plan(['code' => 'X1', 'lines' => [['item_id' => $paper->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '5']]])->assertUnprocessable()
            ->assertJsonValidationErrors(['lines.0.item_id' => 'Choose an item the business sells.']);
        $old = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Old Service', 'unit' => 'Hour', 'sale_price' => '5.00', 'is_active' => false]);
        $this->plan(['code' => 'X1', 'lines' => [['item_id' => $old->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '5']]])->assertUnprocessable()
            ->assertJsonValidationErrors(['lines.0.item_id' => 'Old Service is inactive.']);
        $this->plan(['code' => 'X1', 'lines' => [['item_id' => $this->seat->id, 'billing_model' => 'tiered', 'quantity' => '0', 'unit_price' => '-1']]])->assertUnprocessable()
            ->assertJsonValidationErrors(['lines.0.billing_model', 'lines.0.quantity', 'lines.0.unit_price']);

        // Within each unit's limit, in one of the business's currencies.
        $this->plan(['code' => 'X1', 'interval_count' => 61])->assertUnprocessable()->assertJsonValidationErrors('interval_count');
        $this->plan(['code' => 'X1', 'currency' => 'GBP'])->assertUnprocessable()->assertJsonValidationErrors('currency');

        // Fixed alone, or per unit alone.
        $basic = $this->plan(['code' => 'BASIC', 'name' => 'Basic Yearly', 'interval_unit' => 'year', 'timing' => 'arrears', 'currency' => 'EUR', 'payment_terms' => 15, 'lines' => [['item_id' => $this->support->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '480']]])
            ->assertCreated()->assertJsonPath('data.billing_model', 'fixed')->assertJsonPath('data.amount', '480.00')->json('data');
        $this->plan(['code' => 'SEATS', 'name' => 'Seats Quarterly', 'interval_count' => 3, 'lines' => [['item_id' => $this->seat->id, 'billing_model' => 'per_unit', 'quantity' => '1', 'unit_price' => '9.99']]])
            ->assertCreated()->assertJsonPath('data.billing_model', 'per_unit');

        // The Plans page: by name, searched by name or code, filtered by status and model.
        $this->assertSame(['Basic Yearly', 'Gold Monthly', 'Seats Quarterly'], array_column($this->getJson(self::PLANS)->assertOk()->json('data'), 'name'));
        $this->getJson(self::PLANS.'?search=gold')->assertOk()->assertJsonPath('data', [[
            'id' => $gold['id'], 'code' => 'GOLD-M', 'name' => 'Gold Monthly', 'status' => 'draft', 'billing_model' => 'hybrid', 'currency' => 'USD',
            'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'amount' => '150.00', 'one_time_amount' => '0.00', 'trial_days' => 0, 'has_usage' => false, 'version' => 1,
        ]])->assertJsonPath('pagination.total', 1);
        $this->assertSame(['Seats Quarterly'], array_column($this->getJson(self::PLANS.'?billing_model=per_unit')->assertOk()->json('data'), 'name'));
        $this->assertSame([], $this->getJson(self::PLANS.'?status=active')->assertOk()->json('data'));

        $this->getJson(self::PLANS."/{$basic['id']}")->assertOk()
            ->assertJsonPath('data.currency', 'EUR')
            ->assertJsonPath('data.payment_terms', 15)
            ->assertJsonPath('data.lines.0.item', 'Support Hours');
        $this->getJson(self::PLANS.'/999999')->assertNotFound();
    }

    public function test_a_plan_is_versioned_once_it_has_been_active_and_moves_between_its_statuses(): void
    {
        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();
        $plan = $this->plan()->assertCreated()->json('data');

        // A draft changes as it likes: no versions yet.
        $plan = $this->putJson(self::PLANS."/{$plan['id']}", $this->form($plan, ['name' => 'Gold']))->assertOk()
            ->assertJsonPath('message', 'Plan "Gold" saved.')->assertJsonPath('data.version', 1)->assertJsonPath('data.versions', [])->json('data');

        // Made active, its first version is kept.
        $plan = $this->postJson(self::PLANS."/{$plan['id']}/status", ['status' => 'active'])->assertOk()
            ->assertJsonPath('message', 'Plan "Gold" activated.')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.has_been_active', true)
            ->assertJsonPath('data.versions.0.version', 1)
            ->assertJsonPath('data.versions.0.made_by', $this->user->name)
            ->assertJsonPath('data.versions.0.amount', '150.00')
            ->json('data');
        $this->assertTrue(ActivityLog::query()->where('description', 'Plan "Gold" (GOLD-M) activated')->exists());

        // Saved as it is: no new version. A price changed: version 2, the first kept as it was.
        $this->putJson(self::PLANS."/{$plan['id']}", $this->form($plan))->assertOk()->assertJsonPath('message', 'Plan "Gold" saved.')->assertJsonCount(1, 'data.versions');
        $lines            = $this->form($plan)['lines'];
        $lines[1]['unit_price'] = '12';
        $plan = $this->putJson(self::PLANS."/{$plan['id']}", $this->form($plan, ['lines' => $lines]))->assertOk()
            ->assertJsonPath('message', 'Plan "Gold" saved as version 2.')
            ->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.amount', '160.00')
            ->assertJsonPath('data.versions.0.version', 2)
            ->assertJsonPath('data.versions.1.version', 1)
            ->json('data');
        $this->assertTrue(ActivityLog::query()->where('description', 'Updated plan "Gold" (GOLD-M), now version 2')->exists());
        $this->getJson(self::PLANS."/{$plan['id']}/versions/1")->assertOk()
            ->assertJsonPath('data.amount', '150.00')
            ->assertJsonPath('data.lines.1', [
                'item_id' => $this->seat->id, 'item' => 'Cloud Seat', 'description' => 'Per seat, per month', 'billing_model' => 'per_unit', 'charge_kind' => null, 'usage_metric' => null, 'usage_unit' => null,
                'quantity' => '5.000', 'included_quantity' => null, 'unit_price' => '10.00', 'tiers' => [], 'discountable' => true, 'amount' => '50.00',
            ])
            ->assertJsonPath('data.addons', []);
        $this->getJson(self::PLANS."/{$plan['id']}/versions/2")->assertOk()->assertJsonPath('data.lines.1.unit_price', '12.00');
        $this->getJson(self::PLANS."/{$plan['id']}/versions/3")->assertNotFound();

        // An item renamed is no change of terms.
        $this->seat->update(['name' => 'Cloud Seat (Pro)']);
        $this->putJson(self::PLANS."/{$plan['id']}", $this->form($plan))->assertOk()->assertJsonPath('data.version', 2);

        // MySQL reads a JSON object back with its keys in an order of its own: the same terms in another order are no change.
        $kept     = CustomerPlanVersion::query()->where('customer_plan_id', $plan['id'])->where('version', 2)->firstOrFail();
        $reversed = array_reverse($kept->snapshot, true);
        $reversed['lines'] = array_map(fn (array $line) => array_reverse($line, true), $reversed['lines']);
        $kept->update(['snapshot' => $reversed]);
        $this->assertNotSame(array_keys($kept->fresh()->snapshot)[0], 'code');
        $this->putJson(self::PLANS."/{$plan['id']}", $this->form($plan))->assertOk()
            ->assertJsonPath('message', 'Plan "Gold" saved.')->assertJsonPath('data.version', 2)->assertJsonCount(2, 'data.versions');

        // Its currency stays.
        $this->putJson(self::PLANS."/{$plan['id']}", $this->form($plan, ['currency' => 'EUR']))->assertUnprocessable()
            ->assertJsonValidationErrors(['currency' => 'A plan keeps its currency once it has been active. Make another plan for another currency.']);

        // Inactive, then archived - never deleted, and kept as it is until restored.
        $this->postJson(self::PLANS."/{$plan['id']}/status", ['status' => 'inactive'])->assertOk()->assertJsonPath('message', 'Plan "Gold" made inactive.');
        $this->deleteJson(self::PLANS."/{$plan['id']}")->assertStatus(409)->assertJsonPath('message', 'This plan has been active, so it is kept. Archive it instead.');
        $this->postJson(self::PLANS."/{$plan['id']}/status", ['status' => 'archived'])->assertOk()->assertJsonPath('message', 'Plan "Gold" archived.');
        $this->assertSame([], $this->getJson(self::PLANS)->assertOk()->json('data'));
        $this->assertSame(['Gold'], array_column($this->getJson(self::PLANS.'?status=archived')->assertOk()->json('data'), 'name'));
        $this->putJson(self::PLANS."/{$plan['id']}", $this->form($plan))->assertStatus(409)->assertJsonPath('message', 'An archived plan is kept as it is. Restore it to change it.');
        $this->postJson(self::PLANS."/{$plan['id']}/status", ['status' => 'active'])->assertStatus(409)->assertJsonPath('message', 'A plan that is archived cannot be made active.');
        $this->postJson(self::PLANS."/{$plan['id']}/status", ['status' => 'inactive'])->assertOk()->assertJsonPath('message', 'Plan "Gold" restored as inactive.');

        // Active again, on the version it has.
        $this->postJson(self::PLANS."/{$plan['id']}/status", ['status' => 'active'])->assertOk()->assertJsonPath('data.version', 2)->assertJsonCount(2, 'data.versions');
        $this->postJson(self::PLANS."/{$plan['id']}/status", ['status' => 'active'])->assertStatus(409)->assertJsonPath('message', 'A plan that is active cannot be made active.');
        $this->postJson(self::PLANS."/{$plan['id']}/status", ['status' => 'draft'])->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    public function test_a_plan_active_at_once_keeps_its_items(): void
    {
        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();
        $plan = $this->plan(['status' => 'active'])->assertCreated()
            ->assertJsonPath('message', 'Plan "Gold Monthly" added and activated.')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonCount(1, 'data.versions')
            ->json('data');

        // An item on a plan is deactivated, not deleted - and the plan, made inactive, is not made active with it.
        $this->deleteJson("/api/v1/items/{$this->seat->id}")->assertStatus(409)->assertJsonPath('message', 'This item is on subscription plans, so it cannot be deleted. Deactivate it instead.');
        $this->seat->update(['is_active' => false]);
        $this->postJson(self::PLANS."/{$plan['id']}/status", ['status' => 'inactive'])->assertOk();
        $this->postJson(self::PLANS."/{$plan['id']}/status", ['status' => 'active'])->assertStatus(409)
            ->assertJsonPath('message', 'Cloud Seat is inactive. Make it active, or take it off the plan, first.');

        // A line kept keeps its item, active or not; taken off, the plan is active again.
        $this->putJson(self::PLANS."/{$plan['id']}", $this->form($plan))->assertOk()->assertJsonPath('data.lines.1.item_active', false);
        $this->putJson(self::PLANS."/{$plan['id']}", $this->form($plan, ['lines' => [$this->form($plan)['lines'][0]]]))->assertOk()->assertJsonPath('data.billing_model', 'fixed');
        $this->postJson(self::PLANS."/{$plan['id']}/status", ['status' => 'active'])->assertOk();

        // A draft never active is deleted, its lines with it.
        $draft = $this->plan(['code' => 'TRIAL', 'name' => 'Trial Plan', 'lines' => [['item_id' => $this->support->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '0']]])->assertCreated()->json('data');
        $this->deleteJson(self::PLANS."/{$draft['id']}")->assertOk()->assertJsonPath('message', 'Plan deleted.');
        $this->assertSame(0, CustomerPlanLine::query()->where('customer_plan_id', $draft['id'])->count());
        $this->assertTrue(ActivityLog::query()->where('description', 'Deleted plan "Trial Plan" (TRIAL)')->exists());
        $this->assertSame(1, CustomerPlan::query()->count());
    }

    public function test_plans_are_kept_under_manage_plans_and_their_prices_under_manage_pricing(): void
    {
        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();
        $plan = $this->plan()->assertCreated()->json('data');
        $lines            = $this->form($plan)['lines'];
        $lines[0]['unit_price'] = '45';
        $plan = $this->putJson(self::PLANS."/{$plan['id']}", $this->form($plan, ['lines' => $lines]))->assertOk()->assertJsonPath('data.lines.0.unit_price', '45.00')->json('data');

        $this->assertEqualsCanonicalizing(['subscriptions.plans.pricing', 'subscriptions.plans.manage', 'subscriptions.subscriptions.view', 'items.view'], Permissions::expand(['subscriptions.plans.pricing']));
        $this->assertEqualsCanonicalizing(['subscriptions.settings.manage', 'settings.view'], Permissions::expand(['subscriptions.settings.manage']));
        $manager = Permissions::forTemplate('manager', ['subscriptions']);
        $this->assertContains('subscriptions.plans.pricing', $manager);
        $this->assertNotContains('subscriptions.settings.manage', $manager);

        // Viewing: the plans and their versions, without changes, the form's defaults or the settings.
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.view']));
        $this->getJson(self::PLANS)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson(self::PLANS."/{$plan['id']}")->assertOk();
        $this->getJson(self::PLANS.'/defaults')->assertForbidden();
        $this->plan(['code' => 'X1'])->assertForbidden();
        $this->postJson(self::PLANS."/{$plan['id']}/status", ['status' => 'active'])->assertForbidden();
        $this->getJson(self::SETTINGS)->assertForbidden();

        // Managing plans without pricing: their items' sales prices, in the base currency, and the prices a plan has kept.
        Sanctum::actingAs($this->member(['subscriptions.plans.manage']));
        $this->plan(['code' => 'X1', 'currency' => 'EUR'])->assertUnprocessable()
            ->assertJsonValidationErrors(['currency' => 'A plan in another currency is priced by someone who may manage pricing.']);
        $this->plan(['code' => 'X1', 'lines' => [['item_id' => $this->support->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '1']]])->assertCreated()
            ->assertJsonPath('data.lines.0.unit_price', '50.00');
        $cheap = $this->form($plan)['lines'];
        $cheap[0]['unit_price'] = '1';
        $cheap[] = ['item_id' => $this->seat->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '1'];
        $this->putJson(self::PLANS."/{$plan['id']}", $this->form($plan, ['lines' => $cheap]))->assertOk()
            ->assertJsonPath('data.lines.0.unit_price', '45.00')
            ->assertJsonPath('data.lines.1.unit_price', '10.00')
            ->assertJsonPath('data.lines.2.unit_price', '10.00');
        $unpriced = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Consulting', 'unit' => 'Hour']);
        $this->plan(['code' => 'X2', 'lines' => [['item_id' => $unpriced->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '80']]])->assertUnprocessable()
            ->assertJsonValidationErrors(['lines.0.unit_price' => 'Consulting has no sales price. Someone who may manage pricing has to price this line.']);
        $this->postJson(self::PLANS."/{$plan['id']}/status", ['status' => 'active'])->assertOk();
        $this->getJson(self::SETTINGS)->assertForbidden();

        // With pricing: the prices sent, in any of the business's currencies.
        Sanctum::actingAs($this->member(['subscriptions.plans.pricing']));
        $this->plan(['code' => 'X3', 'currency' => 'EUR', 'lines' => [['item_id' => $unpriced->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '80']]])->assertCreated()
            ->assertJsonPath('data.lines.0.unit_price', '80.00');
        $this->plan(['code' => 'X4', 'lines' => [['item_id' => $unpriced->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => null]]])->assertUnprocessable()
            ->assertJsonValidationErrors(['lines.0.unit_price' => 'Enter its price.']);

        // The settings: their own permission.
        Sanctum::actingAs($this->member(['subscriptions.settings.manage']));
        $this->getJson(self::SETTINGS)->assertOk();
        $this->getJson(self::PLANS)->assertForbidden();

        // Nobody else.
        Sanctum::actingAs($this->member(['dashboard.view']));
        $this->getJson(self::PLANS)->assertForbidden();
    }
}
