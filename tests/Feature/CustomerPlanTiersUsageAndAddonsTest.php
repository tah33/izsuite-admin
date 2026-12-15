<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\CustomerPlanVersion;
use App\Models\User\CustomerUsageMetric;
use App\Models\User\Item;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use App\Services\Api\Subscriptions\CustomerPlanPricing;
use App\Support\Permissions;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 20 Phase A2: a plan's other billing models and its add-ons (sections
 * 20.7 and 20.8) - lines priced by graduated or volume tiers, lines metered
 * by the usage metrics of Settings → Customer Subscriptions, Hybrid plans,
 * add-ons of every kind (recurring, one-time, by quantity, by usage), each
 * line's discount eligibility - all kept in a plan's versions, with tiers
 * priced only under Manage Pricing.
 */
class CustomerPlanTiersUsageAndAddonsTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const PLANS = '/api/v1/subscriptions/plans';

    private const METRICS = '/api/v1/subscriptions/usage-metrics';

    private const TIERS = [['up_to' => '10', 'unit_price' => '10'], ['up_to' => null, 'unit_price' => '8', 'flat_fee' => '5']];

    private User $user;

    private Workspace $business;

    private Item $support;

    private Item $seat;

    private Item $calls;

    /** The plans made so far: each its own code. */
    private int $codes = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);

        $this->offerSalesLite();
        $subscriptions = Application::create(['app_key' => 'subscriptions', 'name' => 'Subscriptions', 'family_key' => 'subscriptions', 'edition' => 'full', 'category_id' => Application::sole()->category_id, 'sort_order' => 50, 'is_active' => true, 'status' => 'available']);
        $subscriptions->packages()->attach(Package::pluck('id'));

        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD'])->save();
        $this->business->package()->associate(Package::where('key', 'premium')->sole())->save();

        $this->support = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Support Hours', 'unit' => 'Hour', 'sale_price' => '50.00']);
        $this->seat    = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Cloud Seat', 'unit' => 'Seat', 'sale_price' => '10.00']);
        $this->calls   = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'API Usage', 'unit' => 'Call', 'sale_price' => '0.02']);

        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();
    }

    /** A member whose role holds $permissions, and what they need. */
    private function member(array $permissions): User
    {
        $user = User::factory()->create();
        $role = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => Permissions::expand($permissions)]);
        $this->business->members()->create(['user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);

        return $user;
    }

    private function metric(string $name = 'API Calls', string $unit = 'call'): array
    {
        return $this->postJson(self::METRICS, ['code' => str_replace(' ', '-', $name), 'name' => $name, 'unit' => $unit])->assertCreated()->json('data');
    }

    /** A monthly plan of $lines, in USD - a draft, unless $fields say otherwise. */
    private function plan(array $lines, array $fields = []): TestResponse
    {
        return $this->postJson(self::PLANS, [
            'code' => 'P'.(++$this->codes), 'name' => 'Team', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance',
            'lines' => $lines,
            ...$fields,
        ]);
    }

    private function seats(string $model = 'graduated', array $tiers = self::TIERS, string $quantity = '15'): array
    {
        return ['item_id' => $this->seat->id, 'billing_model' => $model, 'quantity' => $quantity, 'tiers' => $tiers];
    }

    /** $plan's form as saved, to send back with $changes. */
    private function form(array $plan, array $changes = []): array
    {
        $line = fn (array $line) => collect($line)->only(['id', 'item_id', 'description', 'billing_model', 'usage_metric_id', 'quantity', 'included_quantity', 'unit_price', 'tiers', 'discountable'])->all();

        return [
            ...collect($plan)->only(['code', 'name', 'description', 'currency', 'interval_count', 'interval_unit', 'timing', 'payment_terms', 'notes'])->all(),
            'lines'  => array_map($line, $plan['lines']),
            'addons' => array_map($line, $plan['addons']),
            ...$changes,
        ];
    }

    public function test_usage_metrics_are_kept_in_the_settings(): void
    {
        $this->getJson(self::METRICS)->assertOk()->assertJsonPath('data', []);

        $calls = $this->postJson(self::METRICS, ['code' => ' api-calls ', 'name' => ' API Calls ', 'unit' => 'call'])->assertCreated()
            ->assertJsonPath('message', 'Usage metric "API Calls" added.')
            ->assertExactJson(['message' => 'Usage metric "API Calls" added.', 'data' => ['id' => CustomerUsageMetric::sole()->id, 'code' => 'API-CALLS', 'name' => 'API Calls', 'unit' => 'call', 'is_active' => true, 'in_use' => false]])
            ->json('data');
        $this->assertTrue(ActivityLog::query()->where('description', 'Added usage metric "API Calls" (API-CALLS)')->exists());

        $this->postJson(self::METRICS, ['code' => 'API-calls', 'name' => 'Calls again', 'unit' => 'call'])->assertUnprocessable()
            ->assertJsonValidationErrors(['code' => 'Another usage metric has this code.']);
        $this->postJson(self::METRICS, ['code' => 'API CALLS', 'name' => '', 'unit' => ''])->assertUnprocessable()
            ->assertJsonValidationErrors(['code' => 'Use letters, digits, dashes, dots and underscores.', 'name', 'unit']);

        $storage = $this->metric('Storage', 'GB');
        $this->putJson(self::METRICS."/{$storage['id']}", ['code' => 'STORAGE', 'name' => 'Storage Used', 'unit' => 'GB', 'is_active' => false])->assertOk()
            ->assertJsonPath('message', 'Usage metric "Storage Used" saved.')
            ->assertJsonPath('data.is_active', false);
        $this->assertTrue(ActivityLog::query()->where('description', 'Updated usage metric "Storage Used" (STORAGE), now inactive')->exists());
        $this->getJson(self::METRICS)->assertOk()->assertJsonPath('data.*.name', ['API Calls', 'Storage Used']);

        // One a plan meters by is kept: made inactive instead.
        $this->plan([['item_id' => $this->calls->id, 'billing_model' => 'metered', 'usage_metric_id' => $calls['id'], 'unit_price' => '0.01']])->assertCreated();
        $this->getJson(self::METRICS)->assertOk()->assertJsonPath('data.0.in_use', true)->assertJsonPath('data.1.in_use', false);
        $this->deleteJson(self::METRICS."/{$calls['id']}")->assertStatus(409)->assertJsonPath('message', 'A plan meters API Calls, so it is kept. Make it inactive instead.');
        $this->deleteJson(self::METRICS."/{$storage['id']}")->assertOk()->assertJsonPath('message', 'Usage metric deleted.');
        $this->assertTrue(ActivityLog::query()->where('description', 'Deleted usage metric "Storage Used" (STORAGE)')->exists());

        // Another business's is not found.
        $other = $this->businessOf($this->signIn());
        $theirs = $other->customerUsageMetrics()->create(['code' => 'THEIRS', 'name' => 'Theirs', 'unit' => 'call']);
        Sanctum::actingAs($this->user);
        $this->putJson(self::METRICS."/{$theirs->id}", ['code' => 'MINE', 'name' => 'Mine', 'unit' => 'call'])->assertNotFound();
        $this->deleteJson(self::METRICS."/{$theirs->id}")->assertNotFound();

        // Read with View Subscriptions, for a plan's metered lines; kept with the settings' Manage.
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.view']));
        $this->getJson(self::METRICS)->assertOk()->assertJsonCount(1, 'data');
        $this->postJson(self::METRICS, ['code' => 'X', 'name' => 'X', 'unit' => 'x'])->assertForbidden();
        Sanctum::actingAs($this->member(['subscriptions.settings.manage']));
        $this->getJson(self::METRICS)->assertOk();
        $this->postJson(self::METRICS, ['code' => 'X', 'name' => 'X', 'unit' => 'x'])->assertCreated();

        // Turned off, they can be read but not changed.
        Sanctum::actingAs($this->user);
        $this->postJson('/api/v1/apps/subscriptions/deactivate')->assertOk();
        $this->getJson(self::METRICS)->assertOk();
        $this->postJson(self::METRICS, ['code' => 'Y', 'name' => 'Y', 'unit' => 'y'])->assertForbidden();
    }

    public function test_graduated_and_volume_tiers_price_a_line(): void
    {
        // Graduated: 10 at 10, then 5 at 8 with its flat 5.
        $plan = $this->plan([$this->seats()])->assertCreated()
            ->assertJsonPath('data.billing_model', 'graduated')
            ->assertJsonPath('data.amount', '145.00')
            ->assertJsonPath('data.lines.0.unit_price', '0.00')
            ->assertJsonPath('data.lines.0.tiers', [['up_to' => '10.000', 'unit_price' => '10.00', 'flat_fee' => '0.00'], ['up_to' => null, 'unit_price' => '8.00', 'flat_fee' => '5.00']])
            ->json('data');

        // Volume: all 15 at the tier they fall in, 8, with its flat 5. Beside a fixed line, Hybrid.
        $this->putJson(self::PLANS."/{$plan['id']}", $this->form($plan, ['lines' => [
            $this->seats('volume'),
            ['item_id' => $this->support->id, 'billing_model' => 'fixed', 'quantity' => '2', 'unit_price' => '50', 'tiers' => self::TIERS],
        ]]))->assertOk()
            ->assertJsonPath('data.billing_model', 'hybrid')
            ->assertJsonPath('data.amount', '225.00')
            ->assertJsonPath('data.lines.1.tiers', []);
        $this->getJson(self::PLANS.'?billing_model=hybrid')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.has_usage', false);
        $this->getJson(self::PLANS.'?billing_model=volume')->assertOk()->assertJsonCount(0, 'data');

        // The tiers in order: each but the last up to more than the one before, the last up to none - each priced.
        $this->plan([$this->seats(tiers: [])])->assertUnprocessable()->assertJsonValidationErrors(['lines.0.tiers' => 'Give it its tiers.']);
        $this->plan([$this->seats(tiers: [['up_to' => null, 'unit_price' => '8']])])->assertUnprocessable()
            ->assertJsonValidationErrors(['lines.0.tiers' => 'Give it at least two tiers: one price for every unit is Per unit.']);
        $this->plan([$this->seats(tiers: array_fill(0, 11, ['up_to' => null, 'unit_price' => '8']))])->assertUnprocessable()
            ->assertJsonValidationErrors(['lines.0.tiers' => 'A line has up to 10 tiers.']);
        $this->plan([$this->seats(tiers: [['up_to' => '10', 'unit_price' => '10'], ['up_to' => '20', 'unit_price' => '8']])])->assertUnprocessable()
            ->assertJsonValidationErrors(['lines.0.tiers.1.up_to' => 'The last tier has no limit: it takes everything above the one before.']);
        $this->plan([$this->seats(tiers: [['up_to' => '', 'unit_price' => '10'], ['up_to' => null, 'unit_price' => '8']])])->assertUnprocessable()
            ->assertJsonValidationErrors(['lines.0.tiers.0.up_to' => 'Enter the quantity this tier goes up to.']);
        $this->plan([$this->seats(tiers: [['up_to' => '10.5', 'unit_price' => '10'], ['up_to' => '10.5', 'unit_price' => '9'], ['up_to' => null, 'unit_price' => '8']])])->assertUnprocessable()
            ->assertJsonValidationErrors(['lines.0.tiers.1.up_to' => 'More than the tier before goes up to (10.5).']);
        $this->plan([$this->seats(tiers: [['up_to' => '10', 'unit_price' => '10'], ['up_to' => null, 'unit_price' => '']])])->assertUnprocessable()
            ->assertJsonValidationErrors(['lines.0.tiers.1.unit_price' => 'Enter its price.']);
        $this->plan([$this->seats(tiers: [['up_to' => '-1', 'unit_price' => '-10', 'flat_fee' => 'a'], ['up_to' => null, 'unit_price' => '8']])])->assertUnprocessable()
            ->assertJsonValidationErrors(['lines.0.tiers.0.up_to', 'lines.0.tiers.0.unit_price', 'lines.0.tiers.0.flat_fee']);
        $this->plan([$this->seats('tiered')])->assertUnprocessable()->assertJsonValidationErrors(['lines.0.billing_model' => 'The selected billing model is invalid.']);

        // Worked out exactly, each part to the cent; no quantity comes to nothing.
        $pricing = new CustomerPlanPricing;
        $tiers   = [['up_to' => '10.000', 'unit_price' => '10.00', 'flat_fee' => '0.00'], ['up_to' => '100.000', 'unit_price' => '8.00', 'flat_fee' => '5.00'], ['up_to' => null, 'unit_price' => '6.50', 'flat_fee' => '0.00']];
        $this->assertSame('100.00', $pricing->amount('graduated', '10', '0', $tiers));
        $this->assertSame('109.00', $pricing->amount('graduated', '10.5', '0', $tiers));
        $this->assertSame('922.50', $pricing->amount('graduated', '115', '0', $tiers));
        $this->assertSame('0.00', $pricing->amount('graduated', '0', '0', $tiers));
        $this->assertSame('100.00', $pricing->amount('volume', '10', '0', $tiers));
        $this->assertSame('85.01', $pricing->amount('volume', '10.001', '0', $tiers));
        $this->assertSame('747.50', $pricing->amount('volume', '115', '0', $tiers));
        $this->assertSame('5.00', $pricing->amount('metered', '1500', '0.01', [], '1000'));
        $this->assertSame('0.00', $pricing->amount('metered', '800', '0.01', [], '1000'));
        $this->assertSame('0.33', $pricing->amount('per_unit', '3.333', '0.10'));
    }

    public function test_metered_lines_charge_the_usage_over_what_they_include(): void
    {
        $calls = $this->metric();

        // Usage alone: Metered Usage, nothing known ahead.
        $this->plan([['item_id' => $this->calls->id, 'billing_model' => 'metered', 'usage_metric_id' => $calls['id'], 'included_quantity' => '1000', 'unit_price' => '0.01', 'quantity' => '7']])->assertCreated()
            ->assertJsonPath('data.billing_model', 'metered')
            ->assertJsonPath('data.amount', '0.00')
            ->assertJsonPath('data.lines.0.usage_metric_id', $calls['id'])
            ->assertJsonPath('data.lines.0.usage_metric', 'API Calls')
            ->assertJsonPath('data.lines.0.usage_unit', 'call')
            ->assertJsonPath('data.lines.0.quantity', '0.000')
            ->assertJsonPath('data.lines.0.included_quantity', '1000.000')
            ->assertJsonPath('data.lines.0.unit_price', '0.01');

        // Beside a fixed fee: Hybrid, its price the fee's, usage on top.
        $plan = $this->plan([
            ['item_id' => $this->support->id, 'billing_model' => 'fixed', 'quantity' => '2', 'unit_price' => '50', 'usage_metric_id' => $calls['id'], 'included_quantity' => '5'],
            ['item_id' => $this->calls->id, 'billing_model' => 'metered', 'usage_metric_id' => $calls['id'], 'unit_price' => '0.01'],
        ], ['name' => 'Usage Plan'])->assertCreated()
            ->assertJsonPath('data.billing_model', 'hybrid')
            ->assertJsonPath('data.amount', '100.00')
            ->assertJsonPath('data.lines.0.usage_metric_id', null)
            ->assertJsonPath('data.lines.0.included_quantity', null)
            ->assertJsonPath('data.lines.1.included_quantity', '0.000')
            ->json('data');
        $this->getJson(self::PLANS.'?search=Usage')->assertOk()->assertJsonPath('data.0.has_usage', true);

        // What it meters: one of the business's metrics, active when put on a line.
        $this->plan([['item_id' => $this->calls->id, 'billing_model' => 'metered', 'unit_price' => '0.01']])->assertUnprocessable()
            ->assertJsonValidationErrors(['lines.0.usage_metric_id' => 'Choose what it meters.']);
        $theirs = $this->businessOf(User::factory()->create())->customerUsageMetrics()->create(['code' => 'THEIRS', 'name' => 'Theirs', 'unit' => 'call']);
        $this->plan([['item_id' => $this->calls->id, 'billing_model' => 'metered', 'usage_metric_id' => $theirs->id, 'unit_price' => '0.01', 'included_quantity' => '-1']])->assertUnprocessable()
            ->assertJsonValidationErrors(['lines.0.usage_metric_id' => 'Choose one of your usage metrics.', 'lines.0.included_quantity']);
        $this->putJson(self::METRICS."/{$calls['id']}", ['code' => 'API-CALLS', 'name' => 'API Calls', 'unit' => 'call', 'is_active' => false])->assertOk();
        $this->plan([['item_id' => $this->calls->id, 'billing_model' => 'metered', 'usage_metric_id' => $calls['id'], 'unit_price' => '0.01']])->assertUnprocessable()
            ->assertJsonValidationErrors(['lines.0.usage_metric_id' => 'API Calls is inactive.']);

        // A line keeps its metric made inactive since, but the plan is not made active with it.
        $this->putJson(self::PLANS."/{$plan['id']}", $this->form($plan))->assertOk();
        $this->postJson(self::PLANS."/{$plan['id']}/status", ['status' => 'active'])->assertStatus(409)
            ->assertJsonPath('message', 'API Calls is inactive. Make it active, or take it off the plan, first.');
        $this->putJson(self::METRICS."/{$calls['id']}", ['code' => 'API-CALLS', 'name' => 'API Calls', 'unit' => 'call', 'is_active' => true])->assertOk();
        $this->postJson(self::PLANS."/{$plan['id']}/status", ['status' => 'active'])->assertOk();
    }

    public function test_addons_are_optional_extras_of_every_kind(): void
    {
        $calls      = $this->metric();
        $onboarding = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Onboarding', 'unit' => 'Session', 'sale_price' => '150.00']);

        $plan = $this->plan([['item_id' => $this->support->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '50']], ['addons' => [
            ['item_id' => $this->support->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '20', 'description' => 'Priority support'],
            ['item_id' => $onboarding->id, 'billing_model' => 'one_time', 'quantity' => '1', 'unit_price' => '150', 'discountable' => false],
            ['item_id' => $this->seat->id, 'billing_model' => 'per_unit', 'quantity' => '1', 'unit_price' => '10'],
            ['item_id' => $this->calls->id, 'billing_model' => 'metered', 'usage_metric_id' => $calls['id'], 'unit_price' => '0.02'],
        ]])->assertCreated()
            // The plan's own lines make its model and price: its add-ons are taken apart.
            ->assertJsonPath('data.billing_model', 'fixed')
            ->assertJsonPath('data.amount', '50.00')
            ->assertJsonCount(1, 'data.lines')
            ->assertJsonPath('data.addons.*.billing_model', ['fixed', 'one_time', 'per_unit', 'metered'])
            ->assertJsonPath('data.addons.0.description', 'Priority support')
            ->assertJsonPath('data.addons.1.discountable', false)
            ->assertJsonPath('data.addons.2.discountable', true)
            ->assertJsonPath('data.addons.3.usage_metric', 'API Calls')
            ->json('data');

        // A plan is not one-time charges alone (Phase D1: a line may be one-time besides); up to 20 add-ons.
        $this->plan([['item_id' => $onboarding->id, 'billing_model' => 'one_time', 'quantity' => '1', 'unit_price' => '150']])->assertUnprocessable()
            ->assertJsonValidationErrors(['lines' => 'Add at least one line billed each period: a plan is not one-time charges alone.']);
        $this->plan([['item_id' => $this->support->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '50']], ['addons' => array_fill(0, 21, ['item_id' => $this->seat->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '1'])])
            ->assertUnprocessable()->assertJsonValidationErrors(['addons' => 'A plan has up to 20 add-ons.']);
        $this->plan([['item_id' => $this->support->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '50']], ['addons' => [['item_id' => $this->seat->id, 'billing_model' => 'volume', 'quantity' => '1', 'tiers' => [['up_to' => '5', 'unit_price' => '']]]]])
            ->assertUnprocessable()->assertJsonValidationErrors(['addons.0.tiers' => 'Give it at least two tiers: one price for every unit is Per unit.']);

        // An item an add-on has is not deleted.
        $this->deleteJson("/api/v1/items/{$onboarding->id}")->assertStatus(409);

        // Kept in its versions; an add-on taken off makes the next.
        $plan = $this->postJson(self::PLANS."/{$plan['id']}/status", ['status' => 'active'])->assertOk()->json('data');
        $this->getJson(self::PLANS."/{$plan['id']}/versions/1")->assertOk()
            ->assertJsonCount(4, 'data.addons')
            ->assertJsonPath('data.addons.1', [
                'item_id' => $onboarding->id, 'item' => 'Onboarding', 'description' => null, 'billing_model' => 'one_time', 'charge_kind' => 'other', 'usage_metric' => null, 'usage_unit' => null,
                'quantity' => '1.000', 'included_quantity' => null, 'unit_price' => '150.00', 'tiers' => [], 'discountable' => false, 'amount' => '150.00',
            ])
            ->assertJsonPath('data.addons.3.usage_metric', 'API Calls')
            ->assertJsonPath('data.addons.3.amount', null);
        $this->putJson(self::PLANS."/{$plan['id']}", $this->form($plan))->assertOk()->assertJsonPath('data.version', 1);
        $form = $this->form($plan);
        array_splice($form['addons'], 1, 1);
        $this->putJson(self::PLANS."/{$plan['id']}", $form)->assertOk()
            ->assertJsonPath('message', 'Plan "Team" saved as version 2.')
            ->assertJsonCount(3, 'data.addons');
        $this->assertSame(4, $this->business->customerPlans()->sole()->allLines()->count());
    }

    public function test_versions_keep_tiers_usage_and_discounts_and_older_versions_their_terms(): void
    {
        $calls = $this->metric();
        $plan  = $this->plan([$this->seats(), ['item_id' => $this->calls->id, 'billing_model' => 'metered', 'usage_metric_id' => $calls['id'], 'included_quantity' => '100', 'unit_price' => '0.01']], ['status' => 'active'])
            ->assertCreated()->json('data');
        $this->getJson(self::PLANS."/{$plan['id']}/versions/1")->assertOk()
            ->assertJsonPath('data.amount', '145.00')
            ->assertJsonPath('data.lines.0.tiers.1', ['up_to' => null, 'unit_price' => '8.00', 'flat_fee' => '5.00'])
            ->assertJsonPath('data.lines.0.amount', '145.00')
            ->assertJsonPath('data.lines.1.included_quantity', '100.000')
            ->assertJsonPath('data.lines.1.usage_unit', 'call')
            ->assertJsonPath('data.lines.1.amount', null);

        // Saved as it is, or with a metric renamed: no change. MySQL's key order in a tier is none either.
        $this->putJson(self::PLANS."/{$plan['id']}", $this->form($plan))->assertOk()->assertJsonPath('message', 'Plan "Team" saved.');
        $this->putJson(self::METRICS."/{$calls['id']}", ['code' => 'API-CALLS', 'name' => 'Requests', 'unit' => 'request'])->assertOk();
        $kept     = CustomerPlanVersion::query()->where('customer_plan_id', $plan['id'])->sole();
        $snapshot = $kept->snapshot;
        $snapshot['lines'][0]['tiers'] = array_map(fn (array $tier) => array_reverse($tier, true), $snapshot['lines'][0]['tiers']);
        $kept->update(['snapshot' => $snapshot]);
        $this->putJson(self::PLANS."/{$plan['id']}", $this->form($plan))->assertOk()->assertJsonPath('data.version', 1);

        // A tier's price, the usage included, or a line's discount: each a change of terms.
        $form = $this->form($plan);
        $form['lines'][0]['tiers'][1]['unit_price'] = '7.50';
        $plan = $this->putJson(self::PLANS."/{$plan['id']}", $form)->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.amount', '142.50')->json('data');
        $form = $this->form($plan);
        $form['lines'][1]['included_quantity'] = '200';
        $plan = $this->putJson(self::PLANS."/{$plan['id']}", $form)->assertOk()->assertJsonPath('data.version', 3)->json('data');
        $form = $this->form($plan);
        $form['lines'][0]['discountable'] = false;
        $plan = $this->putJson(self::PLANS."/{$plan['id']}", $form)->assertOk()->assertJsonPath('data.version', 4)->assertJsonPath('data.lines.0.discountable', false)->json('data');
        $this->getJson(self::PLANS."/{$plan['id']}/versions/4")->assertOk()->assertJsonPath('data.lines.0.discountable', false)->assertJsonPath('data.lines.1.usage_metric', 'Requests');

        // A version kept before Phase A2 - no add-ons, its lines no tiers, usage or discounts - has the terms of a plan without them.
        $old = $this->plan([['item_id' => $this->support->id, 'billing_model' => 'fixed', 'quantity' => '2', 'unit_price' => '50']], ['status' => 'active', 'name' => 'Old'])->assertCreated()->json('data');
        $kept     = CustomerPlanVersion::query()->where('customer_plan_id', $old['id'])->sole();
        $snapshot = $kept->snapshot;
        unset($snapshot['addons']);
        $snapshot['lines'] = array_map(fn (array $line) => collect($line)->only(['item_id', 'item', 'description', 'billing_model', 'quantity', 'unit_price', 'amount'])->all(), $snapshot['lines']);
        $kept->update(['snapshot' => $snapshot]);
        $this->getJson(self::PLANS."/{$old['id']}/versions/1")->assertOk()->assertJsonPath('data.addons', [])->assertJsonPath('data.lines.0.discountable', true);
        $this->putJson(self::PLANS."/{$old['id']}", $this->form($old))->assertOk()->assertJsonPath('message', 'Plan "Old" saved.')->assertJsonCount(1, 'data.versions');
    }

    public function test_without_manage_pricing_a_lines_tiers_stay_as_they_are(): void
    {
        $calls = $this->metric();
        $plan  = $this->plan([$this->seats()])->assertCreated()->json('data');

        Sanctum::actingAs($this->member(['subscriptions.plans.manage']));

        // No line is made tiered.
        $this->plan([$this->seats()])->assertUnprocessable()
            ->assertJsonValidationErrors(['lines.0.billing_model' => 'Its tiers are set by someone who may manage pricing.']);

        // A tiered line keeps its tiers, whatever is sent - its quantity is theirs to change.
        $form = $this->form($plan);
        $form['lines'][0]['tiers'][0]['unit_price'] = '1';
        $form['lines'][0]['quantity']               = '20';
        $this->putJson(self::PLANS."/{$plan['id']}", $form)->assertOk()
            ->assertJsonPath('data.lines.0.tiers.0.unit_price', '10.00')
            ->assertJsonPath('data.amount', '185.00');

        // Nor is it made otherwise.
        foreach (['volume', 'per_unit'] as $model) {
            $form = $this->form($plan);
            $form['lines'][0]['billing_model'] = $model;
            $form['lines'][0]['unit_price']    = '1';
            $this->putJson(self::PLANS."/{$plan['id']}", $form)->assertUnprocessable()
                ->assertJsonValidationErrors(['lines.0.billing_model' => 'Its tiers are set by someone who may manage pricing.']);
        }

        // A metered line, or an add-on of theirs, takes its item's sales price.
        $form            = $this->form($plan);
        $form['lines'][] = ['item_id' => $this->calls->id, 'billing_model' => 'metered', 'usage_metric_id' => $calls['id'], 'unit_price' => '1'];
        $form['addons']  = [['item_id' => $this->support->id, 'billing_model' => 'one_time', 'quantity' => '1', 'unit_price' => '1']];
        $this->putJson(self::PLANS."/{$plan['id']}", $form)->assertOk()
            ->assertJsonPath('data.lines.1.unit_price', '0.02')
            ->assertJsonPath('data.addons.0.unit_price', '50.00')
            ->assertJsonPath('data.billing_model', 'hybrid');
    }
}
