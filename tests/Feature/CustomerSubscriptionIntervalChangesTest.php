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
 * Doc 20 Phase E3b: an active subscription moved to a plan billed at another
 * interval or timing (section 20.18), the same subscription kept - its
 * billing begun again from the day it takes effect:
 *
 * - today: its period under way ends the day before, its old plan's days
 *   from today credited; the new plan's first period begins today, invoiced
 *   at once;
 * - on a day chosen: made as that day begins, its first period invoiced by
 *   that day's run;
 * - at its next renewal: billed in arrears to in advance, both periods billed
 *   that day;
 * - in its trial: its schedule simply becomes the new plan's;
 * - where nothing of its period would be credited, at its next renewal alone.
 */
class CustomerSubscriptionIntervalChangesTest extends TestCase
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


    /** Yearly: 2 support hours at $500.00 and seats at $80.00 yearly in advance, charged or credited at once - as $fields say otherwise. */
    private function yearly(array $fields = []): array
    {
        return $this->plan([
            'code' => 'YRL', 'name' => 'Yearly', 'interval_unit' => 'year', 'proration' => 'immediate',
            'lines' => [
                ['item_id' => $this->items['support']->id, 'billing_model' => 'fixed', 'quantity' => '2', 'unit_price' => '500'],
                ['item_id' => $this->items['seat']->id, 'billing_model' => 'per_unit', 'quantity' => '5', 'unit_price' => '80'],
            ],
            ...$fields,
        ]);
    }

    /** $quantity support hours at $50.00 monthly, billed as $timing - charged or credited at once. */
    private function hours(string $code, string $timing, string $quantity): array
    {
        return $this->plan(['code' => $code, 'name' => "Hours {$code}", 'timing' => $timing, 'proration' => 'immediate', 'lines' => [['item_id' => $this->items['support']->id, 'billing_model' => 'fixed', 'quantity' => $quantity, 'unit_price' => '50']]]);
    }

    /** Its period $number's first and last day (from 1). */
    private function daysOf(array $subscription, int $number): array
    {
        $row = CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $subscription['id'])->where('kind', 'period')->where('sequence', $number - 1)->sole();

        return [$row->starts_on->toDateString(), $row->ends_on->toDateString()];
    }

    public function test_moved_today_to_a_plan_billed_yearly_its_billing_begins_again_from_today(): void
    {
        $sub    = $this->subscribe($this->starter());
        $yearly = $this->yearly();
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-01-16');

        // January's 16 days from today credited from its invoice; nothing of Yearly prorated - its first year begins today, billed whole.
        $data    = ['reason' => 'Billed yearly'];
        $preview = $this->move($sub, $yearly, $data, true)->assertOk()->json('data');

        $this->assertSame([['interval_count' => 1, 'interval_unit' => 'year', 'timing' => 'advance'], 'downgrade', '180.00', '1800.00'], [$preview['to_billing'], $preview['direction'], $preview['from_amount'], $preview['amount']]);
        $this->assertSame(['reference' => 'SUB-00001/1', 'ends_on' => '2027-01-31', 'days' => 16, 'of_days' => 31], $preview['period']);
        $this->assertSame(['92.90', '0.00', null, '2027-01-16'], [$preview['credit_amount'], $preview['charge_amount'], $preview['charges'], $preview['next_invoice_on']]);
        $this->assertSame([['credit', 'Support Hours', '2.000', '25.81', '51.62'], ['credit', 'Cloud Seat', '8.000', '5.16', '41.28']], array_map(fn (array $row) => [$row['kind'], $row['name'], $row['quantity'], $row['unit_price'], $row['net']], $preview['adjustments']));
        $this->assertSame(['reference' => 'SUB-00001/2', 'starts_on' => '2027-01-16', 'ends_on' => '2028-01-15', 'bill_on' => '2027-01-16', 'amount' => '1800.00'], $preview['first_period']);

        $made   = $this->move($sub, $yearly, $data)->assertOk()->assertJsonPath('message', 'Subscription SUB-00001 moved to Yearly.')->json('data');
        $change = $made['changes'][0];

        // The same subscription, billed yearly from today: January ends yesterday, and its first year is invoiced at once.
        $this->assertSame(['SUB-00001', 'Yearly', 1, 'year', 'advance', '1800.00'], [$made['number'], $made['plan']['name'], $made['interval_count'], $made['interval_unit'], $made['timing'], $made['amount']]);
        $this->assertSame(['2027-01-16', '2028-01-15', '2027-01-16', '2028-01-16'], [$made['schedule']['period_start'], $made['schedule']['period_end'], $made['schedule']['anchor_on'], $made['schedule']['next_invoice_date']]);
        $this->assertSame([['interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance'], ['interval_count' => 1, 'interval_unit' => 'year', 'timing' => 'advance'], 'downgrade', '92.90', '0.00', 'CN-00001', null], [$change['from_billing'], $change['to_billing'], $change['direction'], $change['credit_amount'], $change['charge_amount'], $change['credit_note']['number'], $change['invoice']]);
        $this->assertSame(['plan_changed', '2027-01-16', 'Starter to Yearly, a downgrade, billed yearly in advance: Billed yearly'], [$made['history'][0]['event'], $made['history'][0]['effective_on'], $made['history'][0]['note']]);
        $this->assertSame(['2027-01-16', 1], [CustomerSubscriptionChange::query()->sole()->anchor_on->toDateString(), CustomerSubscriptionChange::query()->sole()->anchor_sequence]);
        $this->assertSame([['Support Hours', '2', '500.00', null], ['Cloud Seat', '10', '80.00', null]], $this->linesOf($this->invoiceOf($sub, 2)));
        $this->assertSame(['2027-01-16', '2028-01-15'], $this->daysOf($sub, 2));
        $this->assertSame([['Support Hours', '2', '25.81', null], ['Cloud Seat', '8', '5.16', null]], $this->linesOf(SalesDocument::query()->where('type', DocumentType::CreditNote->value)->with('lines')->sole()));
        $this->assertTrue(ActivityLog::query()->where('description', 'Moved subscription SUB-00001 from Starter to Yearly (change 1), a downgrade, billed yearly in advance - USD 92.90 credited')->exists());

        // Nothing more till its next year.
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 0 periods.');
        $this->travelToDay('2028-01-16');
        $this->runSchedule('Billed 1 period.');
        $this->assertSame(['2028-01-16', '2029-01-15'], $this->daysOf($sub, 3));
    }

    public function test_on_a_day_chosen_its_billing_begins_again_then_its_first_period_invoiced_by_that_days_run(): void
    {
        $sub    = $this->subscribe($this->starter());
        $yearly = $this->yearly();
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-01-05');

        // From 20 Jan: January's 12 days from then credited, its first year from then.
        $data    = ['effective' => 'date', 'effective_on' => '2027-01-20', 'reason' => 'Billed yearly'];
        $preview = $this->move($sub, $yearly, $data, true)->assertOk()->json('data');
        $this->assertSame(['2027-01-20', '69.66', false, null, '2027-01-20'], [$preview['effective_on'], $preview['credit_amount'], $preview['credit_estimated'], $preview['charges'], $preview['next_invoice_on']]);
        $this->assertSame(['reference' => 'SUB-00001/2', 'starts_on' => '2027-01-20', 'ends_on' => '2028-01-19', 'bill_on' => '2027-01-20', 'amount' => '1800.00'], $preview['first_period']);

        $this->move($sub, $yearly, $data)->assertOk()->assertJsonPath('message', 'Plan change 1 of SUB-00001 scheduled.');
        $this->assertTrue(ActivityLog::query()->where('description', 'Scheduled moving subscription SUB-00001 from Starter to Yearly (change 1) for 20 Jan 2027, billed yearly in advance')->exists());

        // February is not invoiced ahead of it.
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/invoice-now")->assertStatus(409)
            ->assertJsonPath('message', 'SUB-00001 changes plan on 20 Jan 2027: its period from 01 Feb 2027 is invoiced once it has.');

        // On its day: made by the schedule, then its first year invoiced by the same run.
        $this->travelToDay('2027-01-20');
        $this->runSchedule('Billed 1 period.');
        $shown  = $this->getJson(self::SUBSCRIPTIONS."/{$sub['id']}")->assertOk()->json('data');
        $change = $shown['changes'][0];

        $this->assertSame(['Yearly', 'year', 'applied', '69.66', 'CN-00001', null, '2028-01-20'], [$shown['plan']['name'], $shown['interval_unit'], $change['status'], $change['credit_amount'], $change['credit_note']['number'], $change['billing_note'], $shown['schedule']['next_invoice_date']]);
        $this->assertSame([['Support Hours', '2', '19.35', null], ['Cloud Seat', '8', '3.87', null]], $this->linesOf(SalesDocument::query()->where('type', DocumentType::CreditNote->value)->with('lines')->sole()));
        $this->assertSame([['Support Hours', '2', '500.00', null], ['Cloud Seat', '10', '80.00', null]], $this->linesOf($this->invoiceOf($sub, 2)));
        $this->assertSame(['2027-01-20', '2028-01-19'], $this->daysOf($sub, 2));
        $this->assertTrue(ActivityLog::query()->where('description', 'Moved subscription SUB-00001 from Starter to Yearly (change 1) as scheduled on 20 Jan 2027, a downgrade, billed yearly in advance - USD 69.66 credited')->exists());
    }

    public function test_at_its_next_renewal_from_billed_in_arrears_to_in_advance_both_periods_are_billed_that_day(): void
    {
        $sub     = $this->subscribe($this->hours('ARR', 'arrears', '1'), ['lines' => [['quantity' => null]]]);
        $advance = $this->hours('ADV', 'advance', '2');
        $this->runSchedule('Billed 0 periods.');
        $this->travelToDay('2027-01-16');

        // Billed in arrears: at its next renewal alone - February then its first period billed in advance.
        $data = ['lines' => [['quantity' => null]], 'effective' => 'renewal'];
        $this->move($sub, $advance, ['lines' => [['quantity' => null]]], true)->assertUnprocessable()->assertJsonValidationErrors(['effective' => 'It is billed in arrears: its period is billed whole as it ends. Change its plan at its next renewal.']);
        $preview = $this->move($sub, $advance, $data, true)->assertOk()->json('data');
        $this->assertSame(['2027-02-01', 'arrears', 'upgrade', ['interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance']], [$preview['effective_on'], $preview['not_prorated'], $preview['direction'], $preview['to_billing']]);
        $this->assertSame(['reference' => 'SUB-00001/2', 'starts_on' => '2027-02-01', 'ends_on' => '2027-02-28', 'bill_on' => '2027-02-01', 'amount' => '100.00'], $preview['first_period']);
        $this->move($sub, $advance, $data)->assertOk();

        // 1 Feb: January billed in arrears on its old plan, February in advance on its new one.
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 2 periods.');
        $shown = $this->getJson(self::SUBSCRIPTIONS."/{$sub['id']}")->assertOk()->json('data');

        $this->assertSame([['Support Hours', '1', '50.00', null]], $this->linesOf($this->invoiceOf($sub, 1)));
        $this->assertSame([['Support Hours', '2', '50.00', null]], $this->linesOf($this->invoiceOf($sub, 2)));
        $this->assertSame(['Hours ADV', 'advance', 'applied', '2027-03-01'], [$shown['plan']['name'], $shown['timing'], $shown['changes'][0]['status'], $shown['schedule']['next_invoice_date']]);

        $this->travelToDay('2027-03-01');
        $this->runSchedule('Billed 1 period.');
        $this->assertSame(['2027-03-01', '2027-03-31'], $this->daysOf($sub, 3));
    }

    public function test_in_its_trial_its_schedule_simply_becomes_the_new_plans(): void
    {
        $sub    = $this->subscribe($this->starter(), ['trial_end_date' => '2027-02-15', 'anchor_date' => '2027-02-15']);
        $yearly = $this->yearly();
        $this->travelToDay('2027-01-10');

        $preview = $this->move($sub, $yearly, [], true)->assertOk()->json('data');
        $this->assertSame(['trial', null, '0.00', '2027-02-15'], [$preview['not_prorated'], $preview['period'], $preview['credit_amount'], $preview['next_invoice_on']]);
        $this->assertSame(['reference' => 'SUB-00001/1', 'starts_on' => '2027-02-15', 'ends_on' => '2028-02-14', 'bill_on' => '2027-02-15', 'amount' => '1800.00'], $preview['first_period']);

        // Its trial kept; billed yearly from its end - nothing to begin again.
        $moved = $this->move($sub, $yearly, [])->assertOk()->json('data');
        $this->assertSame(['trialing', 'Yearly', 'year', '2027-02-15', '2027-02-15'], [$moved['status'], $moved['plan']['name'], $moved['interval_unit'], $moved['trial_end_date'], $moved['schedule']['next_invoice_date']]);
        $this->assertNull(CustomerSubscriptionChange::query()->sole()->anchor_on);

        $this->travelToDay('2027-02-15');
        $this->runSchedule('Billed 1 period.');
        $this->assertSame(['2027-02-15', '2028-02-14'], $this->daysOf($sub, 1));
        $this->assertSame([['Support Hours', '2', '500.00', null], ['Cloud Seat', '10', '80.00', null]], $this->linesOf($this->invoiceOf($sub, 1)));
    }

    public function test_where_nothing_of_its_period_would_be_credited_its_billing_begins_again_at_its_next_renewal(): void
    {
        $sub    = $this->subscribe($this->starter(['proration' => 'none']));
        $yearly = $this->yearly();
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-01-16');

        // It prorates nothing: its period under way is not cut short - at its next renewal it may.
        $message = 'It prorates nothing, so its period under way cannot be cut short for a plan billed otherwise. Change its plan at its next renewal.';
        $this->move($sub, $yearly, [], true)->assertUnprocessable()->assertJsonValidationErrors(['effective' => $message]);
        $this->move($sub, $yearly, ['effective' => 'date', 'effective_on' => '2027-01-20'], true)->assertUnprocessable()->assertJsonValidationErrors(['effective' => $message]);
        $preview = $this->move($sub, $yearly, ['effective' => 'renewal'], true)->assertOk()->json('data');
        $this->assertSame(['2027-02-01', 'policy', '0.00', '2027-02-01'], [$preview['effective_on'], $preview['not_prorated'], $preview['credit_amount'], $preview['first_period']['starts_on']]);

        // Nor from a period invoiced ahead, which nothing would credit.
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/invoice-now")->assertSuccessful();
        $this->move($sub, $yearly, ['effective' => 'renewal'], true)->assertUnprocessable()
            ->assertJsonValidationErrors(['effective' => 'Its period from 01 Feb 2027 is invoiced already, and its plan credits none of it: move it to a plan billed otherwise once that period has begun.']);
    }
}
