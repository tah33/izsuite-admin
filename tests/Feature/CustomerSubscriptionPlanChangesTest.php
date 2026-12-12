<?php

namespace Tests\Feature;

use App\Enums\DocumentType;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionChange;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\Item;
use App\Models\User\Location;
use App\Models\User\SalesDocument;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use App\Services\Shared\BusinessCalendar;
use App\Support\Permissions;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 20 Phase E3a: an active subscription moved to another plan (section
 * 20.18's upgrades and downgrades), the same subscription kept:
 *
 * - today: its old plan's days credited on a credit note of the period's
 *   invoice, its new plan's charged at once or on its next invoice;
 * - on a day chosen: made as that day begins, credited as whoever scheduled
 *   it - or, missed while an earlier period waited, from its day as a later
 *   period is invoiced, its charges on that invoice;
 * - at its next renewal, and in its trial: nothing prorated;
 * - what it may move to, who may, and what is refused.
 */
class CustomerSubscriptionPlanChangesTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const SUBSCRIPTIONS = '/api/v1/subscriptions/subscriptions';

    private const PLANS = '/api/v1/subscriptions/plans';

    private const SETTINGS = '/api/v1/business-settings/subscriptions';

    private User $user;

    private Workspace $business;

    private Location $dhaka;

    private Contact $karim;

    /** @var array<string, Item> */
    private array $items = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);

        $this->offerSalesLite();
        $subscriptions = Application::create(['app_key' => 'subscriptions', 'name' => 'Subscriptions', 'family_key' => 'subscriptions', 'edition' => 'full', 'category_id' => Application::sole()->category_id, 'sort_order' => 50, 'is_active' => true, 'status' => 'available']);
        $subscriptions->packages()->attach(Package::pluck('id'));

        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD', 'date_format' => 'd M Y'])->save();
        $this->business->package()->associate(Package::where('key', 'premium')->sole())->save();

        $this->dhaka = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK']);
        $this->karim = $this->business->contacts()->create(['name' => 'Karim Rahman', 'role' => 'customer', 'email' => 'karim@example.test', 'customer_payment_terms' => 7]);

        foreach ([['support', 'Support Hours', 'Hour', '50'], ['seat', 'Cloud Seat', 'Seat', '10'], ['priority', 'Priority Support', 'Month', '30'], ['storage', 'Extra Storage', 'GB', '5'], ['migration', 'Migration', 'Job', '100']] as [$key, $name, $unit, $price]) {
            $this->items[$key] = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => $name, 'unit' => $unit, 'sale_price' => $price]);
        }

        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();

        // 1 Jan 2027: its first period, January, invoiced as it starts.
        $this->travelToDay('2027-01-01');
    }

    /** Starter: 2 support hours at $50.00 and seats at $10.00 monthly in advance, charged or credited at once - as $fields say otherwise. */
    private function starter(array $fields = []): array
    {
        return $this->plan([
            'code' => 'STA', 'name' => 'Starter', 'proration' => 'immediate',
            'lines'  => [
                ['item_id' => $this->items['support']->id, 'billing_model' => 'fixed', 'quantity' => '2', 'unit_price' => '50'],
                ['item_id' => $this->items['seat']->id, 'billing_model' => 'per_unit', 'quantity' => '5', 'unit_price' => '10'],
            ],
            'addons' => [['item_id' => $this->items['priority']->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '30']],
            ...$fields,
        ]);
    }

    /** Growth: 4 support hours at $50.00 and seats at $8.00, its add-ons Extra Storage ($5.00 a GB) and a Migration ($100.00 once), added to the next invoice - as $fields say otherwise. */
    private function growth(array $fields = []): array
    {
        return $this->plan([
            'code' => 'GRO', 'name' => 'Growth', 'proration' => 'next_invoice',
            'lines'  => [
                ['item_id' => $this->items['support']->id, 'billing_model' => 'fixed', 'quantity' => '4', 'unit_price' => '50'],
                ['item_id' => $this->items['seat']->id, 'billing_model' => 'per_unit', 'quantity' => '5', 'unit_price' => '8'],
            ],
            'addons' => [
                ['item_id' => $this->items['storage']->id, 'billing_model' => 'per_unit', 'quantity' => '10', 'unit_price' => '5'],
                ['item_id' => $this->items['migration']->id, 'billing_model' => 'one_time', 'charge_kind' => 'installation', 'quantity' => '1', 'unit_price' => '100'],
            ],
            ...$fields,
        ]);
    }

    private function plan(array $fields): array
    {
        return $this->postJson(self::PLANS, ['currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active', ...$fields])->assertCreated()->json('data');
    }

    /** Karim on $plan at Dhaka from today, anchored on it, 8 seats, activated at once and issued automatically - as $fields say otherwise. */
    private function subscribe(array $plan, array $fields = []): array
    {
        $today = app(BusinessCalendar::class)->today($this->business)->toDateString();

        return $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => $this->karim->id, 'customer_plan_id' => $plan['id'], 'plan_version' => $plan['version'], 'location_id' => $this->dhaka->id,
            'start_date' => $today, 'anchor_date' => $today,
            'lines' => [['quantity' => null], ['quantity' => '8']], 'addons' => [],
            'invoice_method' => 'issue', 'status' => 'active', 'agreed' => true,
            ...$fields,
        ])->assertCreated()->json('data');
    }

    /** $subscription moved to $plan as $data says - its lines at the plan's quantities and $seats seats, why given - or (preview) what that comes to. */
    private function move(array $subscription, array $plan, array $data, bool $preview = false, string $seats = '10'): TestResponse
    {
        return $this->postJson(self::SUBSCRIPTIONS."/{$subscription['id']}/plan-changes".($preview ? '/preview' : ''), [
            'customer_plan_id' => $plan['id'], 'plan_version' => $plan['version'],
            'lines' => [['quantity' => null], ['quantity' => $seats]], 'addons' => [],
            'effective' => 'now', 'reason' => 'More seats',
            ...$data,
        ]);
    }

    private function travelToDay(string $day): void
    {
        $this->travelTo(CarbonImmutable::parse("{$day} 09:00", app(BusinessCalendar::class)->timezone($this->business)));
    }

    /** The schedule's hourly run, as the scheduler runs it - no one signed in. */
    private function runSchedule(string $output): void
    {
        $this->app['auth']->forgetGuards();
        $this->artisan('customer-subscriptions:invoice')->expectsOutput($output)->assertSuccessful();
        Sanctum::actingAs($this->user);
    }

    private function member(array $permissions): User
    {
        $user = User::factory()->create();
        $role = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => Permissions::expand($permissions)]);
        $this->business->members()->create(['user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);

        return $user;
    }

    /** Its period $number's invoice (from 1). */
    private function invoiceOf(array $subscription, int $number): ?SalesDocument
    {
        return CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $subscription['id'])->where('kind', 'period')->where('sequence', $number - 1)->first()?->invoice()->with('lines')->first();
    }

    /** Each of its lines: [name, quantity, unit price, discount]. */
    private function linesOf(SalesDocument $document): array
    {
        $money = fn ($amount) => number_format((float) $amount, 2, '.', '');

        return $document->lines->map(fn ($line) => [$line->name, (string) (float) $line->quantity, $money($line->unit_price), $line->discount_value === null ? null : $money($line->discount_value)])->all();
    }

    public function test_moved_today_its_old_plans_days_are_credited_and_its_new_plans_charged_at_once(): void
    {
        $starter = $this->starter();
        $growth  = $this->growth();
        $this->plan(['code' => 'YRL', 'name' => 'Yearly', 'interval_unit' => 'year', 'lines' => [['item_id' => $this->items['support']->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '500']]]);
        $sub = $this->subscribe($starter);
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-01-16');

        // It may move to Growth - not to its own plan, nor one billed yearly.
        $this->getJson(self::SUBSCRIPTIONS."/{$sub['id']}/plan-changes/plans")->assertOk()->assertExactJson(['data' => [
            'plans' => [['id' => $growth['id'], 'code' => 'GRO', 'name' => 'Growth', 'version' => 1]], 'confirmation' => false, 'today' => '2027-01-16',
        ]]);

        // 16 of January's 31 days: Starter's credited from its invoice, Growth's - $380.00 a month with 20 GB - charged at once.
        $data    = ['addons' => [['index' => 0, 'quantity' => '20']], 'reason' => 'More seats and storage'];
        $logged  = ActivityLog::query()->count();
        $preview = $this->move($sub, $growth, $data, true)->assertOk()->json('data');
        $january = $this->invoiceOf($sub, 1);

        $this->assertSame([null, ['name' => 'Starter', 'version' => 1], ['name' => 'Growth', 'version' => 1], 'upgrade', '180.00', '380.00'], [$preview['not_prorated'], $preview['from_plan'], $preview['to_plan'], $preview['direction'], $preview['from_amount'], $preview['amount']]);
        $this->assertSame(['reference' => 'SUB-00001/1', 'ends_on' => '2027-01-31', 'days' => 16, 'of_days' => 31], $preview['period']);
        $this->assertSame(['92.90', false, $january->number, null, '196.13', 'now'], [$preview['credit_amount'], $preview['credit_estimated'], $preview['credit_invoice'], $preview['credit_why'], $preview['charge_amount'], $preview['charges']]);
        $this->assertSame([
            ['credit', 'Support Hours', '2.000', '25.81', '51.62'], ['credit', 'Cloud Seat', '8.000', '5.16', '41.28'],
            ['charge', 'Support Hours', '1', '103.23', '103.23'], ['charge', 'Cloud Seat', '1', '41.29', '41.29'], ['charge', 'Extra Storage', '1', '51.61', '51.61'],
        ], array_map(fn (array $row) => [$row['kind'], $row['name'], $row['quantity'], $row['unit_price'], $row['net']], $preview['adjustments']));
        $this->assertSame($logged, ActivityLog::query()->count(), 'A preview logs nothing.');

        $made   = $this->move($sub, $growth, $data)->assertOk()->assertJsonPath('message', 'Subscription SUB-00001 moved to Growth.')->json('data');
        $change = $made['changes'][0];

        // The same subscription, on Growth from today, its proration Growth's.
        $this->assertSame(['SUB-00001', 'Growth', 1, '380.00', 'next_invoice', ['4.000', '10.000'], ['Extra Storage']], [$made['number'], $made['plan']['name'], $made['plan_version'], $made['amount'], $made['proration'], array_column($made['lines'], 'quantity'), array_column($made['addons'], 'item')]);
        $this->assertSame(['plan', 'applied', 'Starter', 'Growth', 'upgrade', '180.00', '380.00', '196.13', '92.90', 'CN-00001', 'More seats and storage'], [$change['kind'], $change['status'], $change['from_plan']['name'], $change['to_plan']['name'], $change['direction'], $change['from_amount'], $change['to_amount'], $change['charge_amount'], $change['credit_amount'], $change['credit_note']['number'], $change['note']]);
        $this->assertSame(['plan_changed', '2027-01-16', 'Starter to Growth, an upgrade: More seats and storage'], [$made['history'][0]['event'], $made['history'][0]['effective_on'], $made['history'][0]['note']]);
        $this->assertSame(1, CustomerSubscription::query()->count());

        $charged = CustomerSubscriptionPeriod::query()->where('kind', 'change')->sole()->invoice()->with('lines')->first();
        $this->assertSame($change['invoice']['number'], $charged->number);
        $this->assertSame([['Support Hours', '1', '103.23', null], ['Cloud Seat', '1', '41.29', null], ['Extra Storage', '1', '51.61', null]], $this->linesOf($charged));
        $this->assertSame([['Support Hours', '2', '25.81', null], ['Cloud Seat', '8', '5.16', null]], $this->linesOf(SalesDocument::query()->where('type', DocumentType::CreditNote->value)->with('lines')->sole()));
        $this->assertTrue(ActivityLog::query()->where('description', 'Moved subscription SUB-00001 from Starter to Growth (change 1), an upgrade - USD 196.13 charged at once, USD 92.90 credited')->exists());

        // February is billed on Growth.
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 1 period.');
        $this->assertSame([['Support Hours', '4', '50.00', null], ['Cloud Seat', '10', '8.00', null], ['Extra Storage', '20', '5.00', null]], $this->linesOf($this->invoiceOf($sub, 2)));
    }

    public function test_on_a_day_chosen_it_is_made_as_that_day_begins_credited_as_whoever_scheduled_it(): void
    {
        $starter = $this->starter();
        $sub     = $this->subscribe($this->growth(), ['lines' => [['quantity' => null], ['quantity' => '10']]]);
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-01-05');

        // Down to Starter on 20 Jan: 12 of January's days - Growth's credited from its invoice, Starter's added to February's invoice.
        $data    = ['effective' => 'date', 'effective_on' => '2027-01-20', 'reason' => 'Fewer seats'];
        $preview = $this->move($sub, $starter, $data, true, '8')->assertOk()->json('data');

        $this->assertSame(['2027-01-20', 'downgrade', '280.00', '180.00', 12, '108.40', false, '69.68', 'next_invoice', '2027-02-01'], [$preview['effective_on'], $preview['direction'], $preview['from_amount'], $preview['amount'], $preview['period']['days'], $preview['credit_amount'], $preview['credit_estimated'], $preview['charge_amount'], $preview['charges'], $preview['next_invoice_on']]);

        $made = $this->move($sub, $starter, $data, false, '8')->assertOk()->assertJsonPath('message', 'Plan change 1 of SUB-00001 scheduled.')->json('data');
        $this->assertSame(['Growth', 'scheduled', 'date', '2027-01-20', null], [$made['plan']['name'], $made['changes'][0]['status'], $made['changes'][0]['effective'], $made['changes'][0]['effective_on'], $made['changes'][0]['credit_note']]);
        $this->assertTrue(ActivityLog::query()->where('description', 'Scheduled moving subscription SUB-00001 from Growth to Starter (change 1) for 20 Jan 2027')->exists());

        // One at a time; and February is not invoiced ahead of it.
        $this->move($sub, $starter, $data, true, '8')->assertStatus(409)->assertJsonPath('message', 'SUB-00001 has plan change 1 waiting for 20 Jan 2027: cancel it first, to make another.');
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/changes", ['lines' => [['plan_position' => 1, 'quantity' => '12']], 'effective' => 'now'])->assertStatus(409)
            ->assertJsonPath('message', 'SUB-00001 has plan change 1 waiting for 20 Jan 2027: cancel it first, to make another.');
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/invoice-now")->assertStatus(409)
            ->assertJsonPath('message', 'SUB-00001 changes plan on 20 Jan 2027: its period from 01 Feb 2027 is invoiced once it has.');
        $this->assertSame(1, CustomerSubscriptionPeriod::query()->count());

        // Not before its day; on it, made by the schedule - credited as whoever scheduled it.
        $this->travelToDay('2027-01-19');
        $this->runSchedule('Billed 0 periods.');
        $this->assertSame('scheduled', CustomerSubscriptionChange::query()->sole()->status);

        $this->travelToDay('2027-01-20');
        $this->runSchedule('Billed 0 periods.');
        $shown  = $this->getJson(self::SUBSCRIPTIONS."/{$sub['id']}")->assertOk()->json('data');
        $change = $shown['changes'][0];
        $note   = SalesDocument::query()->where('type', DocumentType::CreditNote->value)->with('lines')->sole();

        $this->assertSame(['Starter', '180.00', 'applied', '108.40', '69.68', 'CN-00001', null, null], [$shown['plan']['name'], $shown['amount'], $change['status'], $change['credit_amount'], $change['charge_amount'], $change['credit_note']['number'], $change['invoice'], $change['billing_note']]);
        $this->assertSame([['Support Hours', '4', '19.35', null], ['Cloud Seat', '10', '3.10', null]], $this->linesOf($note));
        $this->assertSame($this->user->id, $note->created_by);
        $this->assertSame(['plan_changed', '2027-01-20', 'Growth to Starter, a downgrade: Fewer seats', null], [$shown['history'][0]['event'], $shown['history'][0]['effective_on'], $shown['history'][0]['note'], $shown['history'][0]['by']]);
        $this->assertTrue(ActivityLog::query()->where('description', 'Moved subscription SUB-00001 from Growth to Starter (change 1) as scheduled on 20 Jan 2027, a downgrade - USD 69.68 to its next invoice, USD 108.40 credited')->exists());

        // February bills Starter, and the days from 20 Jan on it.
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 1 period.');
        $this->assertSame([['Support Hours', '2', '50.00', null], ['Cloud Seat', '8', '10.00', null], ['Support Hours', '1', '38.71', null], ['Cloud Seat', '1', '30.97', null]], $this->linesOf($this->invoiceOf($sub, 2)));
    }

    public function test_missed_its_day_while_an_earlier_period_waited_it_is_made_from_its_day_as_a_later_one_is_invoiced(): void
    {
        $growth = $this->growth();
        $sub    = $this->subscribe($this->starter());

        // Scheduled before January is invoiced: its credit an estimate, worked out from January's invoice as it takes effect.
        $data    = ['effective' => 'date', 'effective_on' => '2027-01-20'];
        $preview = $this->move($sub, $growth, $data, true)->assertOk()->json('data');
        $this->assertSame(['69.68', true, null, null, '108.39', 'now'], [$preview['credit_amount'], $preview['credit_estimated'], $preview['credit_invoice'], $preview['credit_why'], $preview['charge_amount'], $preview['charges']]);
        $this->move($sub, $growth, $data)->assertOk();

        // The schedule did not run till 3 Feb: January billed on Starter first, then February on Growth - with its days from 20 Jan.
        $this->travelToDay('2027-02-03');
        $this->runSchedule('Billed 2 periods.');
        $change   = CustomerSubscriptionChange::query()->sole();
        $february = $this->invoiceOf($sub, 2);

        $this->assertSame([['Support Hours', '2', '50.00', null], ['Cloud Seat', '8', '10.00', null]], $this->linesOf($this->invoiceOf($sub, 1)));
        $this->assertSame([['Support Hours', '4', '50.00', null], ['Cloud Seat', '10', '8.00', null], ['Support Hours', '1', '77.42', null], ['Cloud Seat', '1', '30.97', null]], $this->linesOf($february));
        $this->assertSame(['applied', '69.66', '108.39', $february->id], [$change->status, (string) $change->credit_amount, (string) $change->charge_amount, $change->billedPeriod->sales_document_id]);
        $this->assertSame([['Support Hours', '2', '19.35', null], ['Cloud Seat', '8', '3.87', null]], $this->linesOf(SalesDocument::query()->where('type', DocumentType::CreditNote->value)->with('lines')->sole()));
        $this->assertTrue(ActivityLog::query()->where('description', 'Moved subscription SUB-00001 from Starter to Growth (change 1) as it caught up on 20 Jan 2027, an upgrade - USD 108.39 to its next invoice, USD 69.66 credited')->exists());
    }

    public function test_at_its_next_renewal_and_in_its_trial_nothing_is_prorated(): void
    {
        $starter = $this->starter(['proration' => 'next_renewal']);
        $growth  = $this->growth();
        $sub     = $this->subscribe($starter);
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-01-16');

        foreach ([['effective' => 'now'], ['effective' => 'date', 'effective_on' => '2027-01-20']] as $data) {
            $this->move($sub, $growth, $data, true)->assertUnprocessable()->assertJsonValidationErrors(['effective' => 'Its plan applies a change at the next renewal. Change its plan at its next renewal.']);
        }

        $preview = $this->move($sub, $growth, ['effective' => 'renewal'], true)->assertOk()->json('data');
        $this->assertSame(['2027-02-01', 'policy', [], null, '0.00'], [$preview['effective_on'], $preview['not_prorated'], $preview['adjustments'], $preview['charges'], $preview['credit_amount']]);

        // Waiting, it is cancelled under Change Plans - not under Edit Active Subscriptions alone.
        $id = $this->move($sub, $growth, ['effective' => 'renewal'])->assertOk()->json('data.changes.0.id');
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.edit']));
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/changes/{$id}/cancel")->assertForbidden();
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.change_plan']));
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/changes/{$id}/cancel")->assertOk()->assertJsonPath('data.changes.0.status', 'cancelled');
        $this->assertTrue(ActivityLog::query()->where('description', 'Cancelled plan change 1 (to Growth) of subscription SUB-00001, which was to take effect on 01 Feb 2027')->exists());
        Sanctum::actingAs($this->user);

        // Made again, it is made as February begins - February billed on Growth.
        $this->move($sub, $growth, ['effective' => 'renewal'])->assertOk()->assertJsonPath('data.changes.0.number', 2);
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 1 period.');
        $shown = $this->getJson(self::SUBSCRIPTIONS."/{$sub['id']}")->assertOk()->json('data');
        $this->assertSame(['Growth', 'applied', 'plan_changed', '2027-02-01'], [$shown['plan']['name'], $shown['changes'][0]['status'], $shown['history'][0]['event'], $shown['history'][0]['effective_on']]);
        $this->assertSame([['Support Hours', '4', '50.00', null], ['Cloud Seat', '10', '8.00', null]], $this->linesOf($this->invoiceOf($sub, 2)));

        // In its trial: at once alone - nothing prorated, its trial kept.
        $trial = $this->subscribe($starter, ['trial_end_date' => '2027-02-15', 'anchor_date' => '2027-02-15']);
        $this->move($trial, $growth, ['effective' => 'renewal'], true)->assertUnprocessable()->assertJsonValidationErrors(['effective' => 'In its trial a plan change takes effect at once: nothing is billed until it ends.']);
        $this->assertSame('trial', $this->move($trial, $growth, [], true)->assertOk()->json('data.not_prorated'));
        $moved = $this->move($trial, $growth, [])->assertOk()->json('data');
        $this->assertSame(['trialing', 'Growth', '2027-02-15'], [$moved['status'], $moved['plan']['name'], $moved['trial_end_date']]);
    }

    public function test_who_may_change_its_plan_to_what_and_what_is_refused(): void
    {
        $starter = $this->starter();
        $growth  = $this->growth();
        $sub     = $this->subscribe($starter);
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-01-16');

        // Not without Change Plans; with it, crediting today needs Process Credits and Refunds.
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.edit']));
        $this->getJson(self::SUBSCRIPTIONS."/{$sub['id']}/plan-changes/plans")->assertForbidden();
        $this->move($sub, $growth, [], true)->assertForbidden();
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.change_plan']));
        $this->move($sub, $growth, [], true)->assertStatus(409)
            ->assertJsonPath('message', 'Changing its plan today credits its days on its old plan, which needs Process Credits and Refunds. Change it at its next renewal instead.');
        $this->move($sub, $growth, ['effective' => 'renewal'], true)->assertOk();
        Sanctum::actingAs($this->user);

        // To another active plan at its current version, billed as it is.
        $yearly = $this->plan(['code' => 'YRL', 'name' => 'Yearly', 'interval_unit' => 'year', 'lines' => [['item_id' => $this->items['support']->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '500']]]);
        $draft  = $this->plan(['code' => 'DRF', 'name' => 'Draft Plan', 'status' => 'draft', 'lines' => [['item_id' => $this->items['support']->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '50']]]);
        $this->move($sub, $starter, [], true)->assertUnprocessable()->assertJsonValidationErrors(['customer_plan_id' => 'It is on Starter already: choose another plan.']);
        $this->move($sub, $draft, [], true)->assertUnprocessable()->assertJsonValidationErrors(['customer_plan_id' => 'Draft Plan is not active: only an active plan takes subscriptions.']);
        $this->move($sub, $yearly, ['lines' => [['quantity' => null]]], true)->assertUnprocessable()->assertJsonValidationErrors(['customer_plan_id' => 'Yearly is billed yearly in advance: choose one billed as SUB-00001 is, monthly in advance.']);
        $this->move($sub, ['id' => $growth['id'], 'version' => 2], [], true)->assertUnprocessable()->assertJsonValidationErrors(['plan_version' => 'Growth is now version 1. Look at its lines again.']);

        // Its lines' quantities, a day after today within a year, why - and an active item on it.
        $this->move($sub, $growth, ['lines' => [['quantity' => null], ['quantity' => null]]], true)->assertUnprocessable()->assertJsonValidationErrors(['lines.1.quantity' => 'Enter how many it takes.']);
        $this->move($sub, $growth, ['effective' => 'date', 'effective_on' => '2027-01-16'], true)->assertUnprocessable()->assertJsonValidationErrors(['effective_on' => 'Choose a day after today: to change it today, choose Today.']);
        $this->move($sub, $growth, ['effective' => 'date', 'effective_on' => '2028-01-17'], true)->assertUnprocessable()->assertJsonValidationErrors(['effective_on' => 'Choose a day within a year from today.']);
        $this->move($sub, $growth, ['effective' => 'date'], true)->assertUnprocessable()->assertJsonValidationErrors(['effective_on' => 'Choose the day it changes plan.']);
        $this->move($sub, $growth, ['reason' => ''], true)->assertUnprocessable()->assertJsonValidationErrors(['reason' => 'Say why it changes plan.']);
        $this->items['storage']->update(['is_active' => false]);
        $this->move($sub, $growth, ['addons' => [['index' => 0, 'quantity' => '20']]], true)->assertUnprocessable()->assertJsonValidationErrors(['customer_plan_id' => 'Extra Storage is inactive. Make it active first.']);
        $this->items['storage']->update(['is_active' => true]);

        // Billed in arrears: at its next renewal alone, once its first period has begun.
        $later = $this->plan(['code' => 'ARR', 'name' => 'Arrears', 'timing' => 'arrears', 'proration' => 'immediate', 'lines' => [['item_id' => $this->items['support']->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '50']]]);
        $owed  = $this->plan(['code' => 'AR2', 'name' => 'Arrears Two', 'timing' => 'arrears', 'proration' => 'immediate', 'lines' => [['item_id' => $this->items['support']->id, 'billing_model' => 'fixed', 'quantity' => '2', 'unit_price' => '50']]]);
        $after = $this->subscribe($later, ['lines' => [['quantity' => null]]]);
        $this->move($after, $owed, ['lines' => [['quantity' => null]]], true)->assertUnprocessable()->assertJsonValidationErrors(['effective' => 'It is billed in arrears: its period is billed whole as it ends. Change its plan at its next renewal.']);
        $this->move($after, $owed, ['lines' => [['quantity' => null]], 'effective' => 'renewal'], true)->assertOk()->assertJsonPath('data.not_prorated', 'arrears');

        // Where Settings → Customer Subscriptions asks for it, the customer's confirmation - kept with how it was given.
        $this->putJson(self::SETTINGS, ['subscription_prefix' => 'SUB-', 'default_interval_count' => 1, 'default_interval_unit' => 'month', 'default_timing' => 'advance', 'plan_change_confirmation' => true])->assertOk()->assertJsonPath('data.plan_change_confirmation', true);
        $this->move($sub, $growth, [], true)->assertUnprocessable()->assertJsonValidationErrors(['confirmed' => 'A plan change needs the customer\'s confirmation: tick it once they have confirmed it, and say how.']);
        $change = $this->move($sub, $growth, ['confirmed' => true, 'confirmation' => 'By e-mail on 15 Jan'])->assertOk()->json('data.changes.0');
        $this->assertSame([true, 'By e-mail on 15 Jan'], [$change['confirmed'], $change['confirmation']]);
    }
}
