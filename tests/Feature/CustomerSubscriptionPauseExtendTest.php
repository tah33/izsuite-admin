<?php

namespace Tests\Feature;

use App\Enums\DocumentType;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionPause;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\Item;
use App\Models\User\Location;
use App\Models\User\SalesDocument;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Services\Shared\BusinessCalendar;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 20 Phase E2b: a subscription paused, its term extended (section
 * 20.20's "Extend the Subscription term"):
 *
 * - in advance: nothing billed while it is paused - shown first - and as the
 *   schedule resumes it, its period paused in runs on for the days it had
 *   left, its billing days moved on by the days paused;
 * - in arrears: its period paused in billed as its extended end comes;
 * - paused the day a period begins, before it is invoiced: that one begins
 *   as it resumes;
 * - cancelled at once while paused: its unused days from the day it paused;
 * - a change after it resumes, prorated by its period's own days;
 * - paused again in the days it had left: moved on again;
 * - what is refused.
 */
class CustomerSubscriptionPauseExtendTest extends TestCase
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

        $this->dhaka   = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK']);
        $this->karim   = $this->business->contacts()->create(['name' => 'Karim Rahman', 'role' => 'customer', 'email' => 'karim@example.test', 'customer_payment_terms' => 7]);
        $this->support = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Support Hours', 'unit' => 'Hour', 'sale_price' => '50.00']);
        $this->seat    = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Cloud Seat', 'unit' => 'Seat', 'sale_price' => '10.00']);

        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();

        $this->travelToDay('2027-01-01');
    }

    /** 2 support hours at $50.00 and seats at $10.00 monthly in advance, Charge immediately - as $fields say otherwise. */
    private function plan(array $fields = []): array
    {
        return $this->postJson(self::PLANS, [
            'code' => 'EXT', 'name' => 'Extendable', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active',
            'proration' => 'immediate',
            'lines'     => [
                ['item_id' => $this->support->id, 'billing_model' => 'fixed', 'quantity' => '2', 'unit_price' => '50'],
                ['item_id' => $this->seat->id, 'billing_model' => 'per_unit', 'quantity' => '5', 'unit_price' => '10'],
            ],
            ...$fields,
        ])->assertCreated()->json('data');
    }

    /** Karim on $plan from today, anchored on it, 8 seats, activated at once and issued automatically - as $fields say otherwise. */
    private function subscribe(array $plan, array $fields = []): array
    {
        $today = app(BusinessCalendar::class)->today($this->business)->toDateString();

        return $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => $this->karim->id, 'customer_plan_id' => $plan['id'], 'plan_version' => $plan['version'], 'location_id' => $this->dhaka->id,
            'start_date' => $today, 'anchor_date' => $today, 'lines' => [['quantity' => null], ['quantity' => '8']], 'addons' => [],
            'invoice_method' => 'issue', 'status' => 'active', 'agreed' => true,
            ...$fields,
        ])->assertCreated()->json('data');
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

    /** Paused - or what that would do - for a customer travelling, its term extended, its access kept, resumed by hand: as $data says otherwise. */
    private function pause(array $subscription, array $data = [], bool $preview = false): TestResponse
    {
        return $this->postJson(self::SUBSCRIPTIONS."/{$subscription['id']}/pause".($preview ? '/preview' : ''), ['reason' => 'Customer travelling', 'billing' => 'extend', 'access' => 'keep', 'resumes_on' => null, ...$data]);
    }

    private function resume(array $subscription): TestResponse
    {
        return $this->deleteJson(self::SUBSCRIPTIONS."/{$subscription['id']}/pause");
    }

    private function periodOf(array $subscription, int $number): ?CustomerSubscriptionPeriod
    {
        return CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $subscription['id'])->where('kind', 'period')->where('sequence', $number - 1)->first();
    }

    /** Period $number's days, as kept. */
    private function daysOf(array $subscription, int $number): array
    {
        $period = $this->periodOf($subscription, $number);

        return [$period?->starts_on?->toDateString(), $period?->ends_on?->toDateString()];
    }

    private function shown(array $subscription): array
    {
        return $this->getJson(self::SUBSCRIPTIONS."/{$subscription['id']}")->assertOk()->json('data');
    }

    public function test_in_advance_nothing_is_billed_while_it_is_paused_and_its_billing_days_move_on_by_the_days_paused(): void
    {
        $sub = $this->subscribe($this->plan());
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-01-16');

        // Shown first: January runs on for the 16 days it has left once it resumes, 20 days later - its next invoice on 21 Feb.
        $preview = $this->pause($sub, ['resumes_on' => '2027-02-05'], true)->assertOk()->json('data');
        $this->assertSame([
            'paused_on' => '2027-01-16', 'resumes_on' => '2027-02-05', 'billing' => 'extend', 'access' => 'keep', 'still_billed' => null, 'not_billed' => null,
            'extended'     => ['starts_on' => '2027-01-01', 'ends_on' => '2027-01-31', 'until' => '2027-02-20', 'days' => 20],
            'next_invoice' => ['starts_on' => '2027-02-21', 'ends_on' => '2027-03-20', 'bill_on' => '2027-02-21'], 'adjustment' => null,
        ], $preview);
        $this->assertSame(['starts_on' => '2027-01-01', 'ends_on' => '2027-01-31', 'until' => null, 'days' => null], $this->pause($sub, [], true)->assertOk()->json('data.extended'));

        $paused = $this->pause($sub, ['resumes_on' => '2027-02-05'])->assertOk()->json('data');
        $this->assertSame(['paused', true, 'extend'], [$paused['status'], $paused['schedule']['next_held'], $paused['pause']['billing']]);
        $this->assertSame('Customer travelling - its term extended by the days it is paused, its service access kept, to resume on 05 Feb 2027', $paused['history'][0]['note']);
        $this->assertTrue(ActivityLog::query()->where('description', 'Paused subscription SUB-00001, its term extended by the days it is paused, its service access kept, to resume on 05 Feb 2027: Customer travelling')->exists());
        $this->getJson(self::SUBSCRIPTIONS.'?status=paused')->assertOk()->assertJsonPath('data.0.pause', ['billing' => 'extend', 'resumes_on' => '2027-02-05']);
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/invoice-now")->assertStatus(409)
            ->assertJsonPath('message', 'SUB-00001 is paused, its term extended: its next billing period waits till it resumes, its days moved on by the days paused. Resume it first.');

        // February's day comes and goes: nothing billed, nothing kept.
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 0 periods.');
        $this->assertNull($this->periodOf($sub, 2));

        // Resumed by the schedule on its day: January runs until 20 Feb, its periods from 21 Feb on.
        $this->travelToDay('2027-02-05');
        $this->runSchedule('Billed 0 periods.');
        $resumed = $this->shown($sub);
        $this->assertSame(['active', null], [$resumed['status'], $resumed['pause']]);
        $this->assertSame(['2027-01-01', '2027-02-20', 20, '2027-02-21', '2027-02-21', '2027-02-21', false], [
            $resumed['schedule']['period_start'], $resumed['schedule']['period_end'], $resumed['schedule']['period_paused_days'], $resumed['schedule']['anchor_on'],
            $resumed['schedule']['next_invoice_date'], $resumed['schedule']['next_renewal'], $resumed['schedule']['next_held'],
        ]);
        $this->assertSame(['resumed', 'Its term extended by 20 days: SUB-00001/1 runs until 20 Feb 2027, its billing days moved on from then.', null], [
            ...(fn (array $entry) => [$entry['event'], $entry['note'], $entry['by']])(collect($resumed['history'])->firstWhere('event', 'resumed')),
        ]);
        $this->assertTrue(ActivityLog::query()->where('description', 'Subscription SUB-00001 resumed on 05 Feb 2027, as expected - its term extended by 20 days, its next invoice on 21 Feb 2027')->exists());
        $pause = CustomerSubscriptionPause::query()->sole();
        $this->assertSame([0, '2027-01-01', 31, '2027-02-21', 1], [$pause->extended_sequence, $pause->extended_from->toDateString(), $pause->extended_days, $pause->anchor_on->toDateString(), $pause->anchor_sequence]);
        $this->assertSame(['2027-01-01', '2027-01-31'], $this->daysOf($sub, 1));

        // Billed from its new billing day, month after month.
        $this->travelToDay('2027-02-20');
        $this->runSchedule('Billed 0 periods.');
        $this->travelToDay('2027-02-21');
        $this->runSchedule('Billed 1 period.');
        $this->assertSame(['2027-02-21', '2027-03-20'], $this->daysOf($sub, 2));
        $this->travelToDay('2027-03-21');
        $this->runSchedule('Billed 1 period.');
        $this->assertSame(['2027-03-21', '2027-04-20'], $this->daysOf($sub, 3));
        $this->assertSame(['2027-03-21', '2027-04-20', null, '2027-04-21'], [
            $this->shown($sub)['schedule']['period_start'], $this->shown($sub)['schedule']['period_end'], $this->shown($sub)['schedule']['period_paused_days'], $this->shown($sub)['schedule']['next_invoice_date'],
        ]);
    }

    public function test_in_arrears_its_period_paused_in_is_billed_whole_as_its_extended_end_comes(): void
    {
        $sub = $this->subscribe($this->plan(['timing' => 'arrears']));
        $this->travelToDay('2027-01-10');

        $preview = $this->pause($sub, [], true)->assertOk()->json('data');
        $this->assertSame([null, null, ['starts_on' => '2027-01-01', 'ends_on' => '2027-01-31', 'until' => null, 'days' => null], null], [
            $preview['still_billed'], $preview['not_billed'], $preview['extended'], $preview['next_invoice'],
        ]);
        $this->pause($sub)->assertOk();

        // Its end comes while it is paused: not billed yet - it runs on once it resumes.
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 0 periods.');
        $this->assertNull($this->periodOf($sub, 1));

        // Resumed by hand 36 days on: January runs until 8 Mar, billed on 9 Mar.
        $this->travelToDay('2027-02-15');
        $resumed = $this->resume($sub)->assertOk()->assertJsonPath('message', 'Subscription SUB-00001 resumed.')->json('data');
        $this->assertSame(['2027-01-01', '2027-03-08', 36, '2027-03-09', '2027-03-09'], [
            $resumed['schedule']['period_start'], $resumed['schedule']['period_end'], $resumed['schedule']['period_paused_days'], $resumed['schedule']['anchor_on'], $resumed['schedule']['next_invoice_date'],
        ]);
        $this->assertSame('Its term extended by 36 days: SUB-00001/1 runs until 08 Mar 2027, its billing days moved on from then.', $resumed['history'][0]['note']);
        $this->assertTrue(ActivityLog::query()->where('description', 'Resumed subscription SUB-00001 - its term extended by 36 days, its next invoice on 09 Mar 2027')->exists());

        $this->travelToDay('2027-03-08');
        $this->runSchedule('Billed 0 periods.');
        $this->travelToDay('2027-03-09');
        $this->runSchedule('Billed 1 period.');
        $january = $this->periodOf($sub, 1);
        $this->assertSame(['2027-01-01', '2027-03-08', '2027-03-09', 'invoiced', '180.00'], [
            $january->starts_on->toDateString(), $january->ends_on->toDateString(), $january->bill_on->toDateString(), $january->status, (string) $january->invoice->grand_total,
        ]);
        $this->travelToDay('2027-04-09');
        $this->runSchedule('Billed 1 period.');
        $this->assertSame(['2027-03-09', '2027-04-08'], $this->daysOf($sub, 2));
    }

    public function test_in_arrears_its_first_period_run_on_takes_the_billing_day_of_its_partial_days_with_it(): void
    {
        // From 1 Jan, anchored on 10 Jan: its partial days, 1 to 9 Jan, billed with its first period as it ends.
        $sub = $this->subscribe($this->plan(['timing' => 'arrears', 'proration' => 'next_invoice']), ['anchor_date' => '2027-01-10']);
        $this->assertSame(['2027-02-10', '2027-02-10'], [$sub['schedule']['partial']['bill_on'], $sub['schedule']['next_invoice_date']]);

        // Paused 10 days in its first period: it runs until 19 Feb, its partial days billed with it on 20 Feb.
        $this->travelToDay('2027-01-20');
        $this->pause($sub)->assertOk();
        $this->travelToDay('2027-01-30');
        $resumed = $this->resume($sub)->assertOk()->json('data');
        $this->assertSame(['2027-01-10', '2027-02-19', 10, '2027-02-20', '2027-02-20'], [
            $resumed['schedule']['period_start'], $resumed['schedule']['period_end'], $resumed['schedule']['period_paused_days'],
            $resumed['schedule']['partial']['bill_on'], $resumed['schedule']['next_invoice_date'],
        ]);

        $this->travelToDay('2027-02-10');
        $this->runSchedule('Billed 0 periods.');
        $this->travelToDay('2027-02-20');
        $this->runSchedule('Billed 1 period.');
        $first = $this->periodOf($sub, 1);
        $this->assertSame(['2027-01-10', '2027-02-19', '2027-02-20', bcadd('180.00', $resumed['schedule']['partial']['amount'], 2)], [
            $first->starts_on->toDateString(), $first->ends_on->toDateString(), $first->bill_on->toDateString(), (string) $first->invoice->grand_total,
        ]);
    }

    public function test_paused_the_day_a_period_begins_before_it_is_invoiced_that_period_begins_as_it_resumes(): void
    {
        $sub = $this->subscribe($this->plan());
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-02-01');

        // February's day, not invoiced yet: nothing of it under way - nothing extended.
        $preview = $this->pause($sub, [], true)->assertOk()->json('data');
        $this->assertSame([null, null, null], [$preview['still_billed'], $preview['extended'], $preview['next_invoice']]);
        $this->pause($sub)->assertOk();
        $this->runSchedule('Billed 0 periods.');
        $this->assertNull($this->periodOf($sub, 2));

        $this->travelToDay('2027-02-11');
        $resumed = $this->resume($sub)->assertOk()->json('data');
        $this->assertSame(['2027-02-11', '2027-03-10', null, '2027-02-11', '2027-02-11'], [
            $resumed['schedule']['period_start'], $resumed['schedule']['period_end'], $resumed['schedule']['period_paused_days'], $resumed['schedule']['anchor_on'], $resumed['schedule']['next_invoice_date'],
        ]);
        $this->assertSame('Its term extended by 10 days: its next billing period begins as it resumes.', $resumed['history'][0]['note']);

        $this->runSchedule('Billed 1 period.');
        $this->assertSame([['2027-01-01', '2027-01-31'], ['2027-02-11', '2027-03-10']], [$this->daysOf($sub, 1), $this->daysOf($sub, 2)]);
    }

    public function test_cancelled_at_once_while_paused_its_unused_days_count_from_the_day_it_was_paused(): void
    {
        $sub = $this->subscribe($this->plan());
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-01-16');
        $this->pause($sub)->assertOk();
        $this->travelToDay('2027-01-20');

        // January's 16 days from the pause were kept for it: all unused.
        $cancel  = ['when' => 'now', 'reason' => 'Chose another provider', 'requested_by' => 'customer'];
        $preview = $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/cancellation/preview", $cancel)->assertOk()->json('data');
        $this->assertSame(['reference' => 'SUB-00001/1', 'days' => 16, 'of_days' => 31, 'ends_on' => '2027-01-31', 'amount' => '92.90', 'invoice' => 'INV-00001', 'waiting' => null], $preview['credit']);

        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/cancellation", $cancel)->assertOk()->assertJsonPath('data.status', 'cancelled');
        $note = SalesDocument::query()->where('type', DocumentType::CreditNote->value)->sole();
        $this->assertSame('92.90', (string) $note->grand_total);
        $this->assertNull(CustomerSubscriptionPause::query()->sole()->anchor_on);
    }

    public function test_a_change_after_it_resumes_is_prorated_by_its_periods_own_days(): void
    {
        $sub = $this->subscribe($this->plan());
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-01-16');
        $this->pause($sub)->assertOk();
        $this->travelToDay('2027-01-26');
        $this->resume($sub)->assertOk()->assertJsonPath('data.schedule.period_end', '2027-02-10');

        // 6 days left of January's 31 - its 10 days paused not counted.
        $this->travelToDay('2027-02-05');
        $preview = $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/changes/preview", ['lines' => [['plan_position' => 1, 'quantity' => '10']], 'effective' => 'now'])->assertOk()->json('data');
        $this->assertSame(['reference' => 'SUB-00001/1', 'ends_on' => '2027-02-10', 'days' => 6, 'of_days' => 31], $preview['period']);
        $this->assertSame([['charge', 'Cloud Seat', '2', '1.94', '3.88']], array_map(fn (array $row) => [$row['kind'], $row['name'], (string) (float) $row['quantity'], $row['unit_price'], $row['net']], $preview['adjustments']));
        $this->assertSame('2027-02-11', $this->shown($sub)['schedule']['next_renewal']);
    }

    public function test_paused_again_in_the_days_it_had_left_its_billing_days_move_on_again(): void
    {
        $sub = $this->subscribe($this->plan());
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-01-16');
        $this->pause($sub)->assertOk();
        $this->travelToDay('2027-01-26');
        $this->resume($sub)->assertOk();

        // In January's days left: January extended again, by 3 more days.
        $this->travelToDay('2027-02-05');
        $this->assertSame(['starts_on' => '2027-01-01', 'ends_on' => '2027-02-10', 'until' => null, 'days' => null], $this->pause($sub, [], true)->assertOk()->json('data.extended'));
        $this->pause($sub, ['reason' => 'Travelling again'])->assertOk();
        $this->travelToDay('2027-02-08');
        $resumed = $this->resume($sub)->assertOk()->json('data');
        $this->assertSame(['2027-01-01', '2027-02-13', 13, '2027-02-14', '2027-02-14'], [
            $resumed['schedule']['period_start'], $resumed['schedule']['period_end'], $resumed['schedule']['period_paused_days'], $resumed['schedule']['anchor_on'], $resumed['schedule']['next_invoice_date'],
        ]);
        $this->assertSame([[0, 31, '2027-02-11'], [0, 31, '2027-02-14']], CustomerSubscriptionPause::query()->orderBy('id')->get()
            ->map(fn (CustomerSubscriptionPause $pause) => [$pause->extended_sequence, $pause->extended_days, $pause->anchor_on->toDateString()])->all());

        $this->travelToDay('2027-02-14');
        $this->runSchedule('Billed 1 period.');
        $this->assertSame(['2027-02-14', '2027-03-13'], $this->daysOf($sub, 2));
    }

    public function test_what_is_refused(): void
    {
        // Before its first period begins: it is billed with its partial days and one-time charges.
        $later = $this->subscribe($this->plan(), ['anchor_date' => '2027-01-10']);
        $this->pause($later)->assertStatus(422)
            ->assertJsonPath('errors.billing.0', 'Its first billing period begins on 10 Jan 2027, billed with its partial days and one-time charges: pause it once it has begun, or continue its billing meanwhile.');
        $this->pause($later, ['billing' => 'refund'])->assertStatus(422)->assertJsonValidationErrors('billing');
        $this->assertSame('active', CustomerSubscription::query()->findOrFail($later['id'])->status);
    }
}
