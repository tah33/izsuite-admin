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
 * Doc 20 Phase E2c: a subscription paused with a prorated adjustment
 * (section 20.20's "Apply prorated adjustment"):
 *
 * - in advance, Charge immediately: shown first; as it is paused, the period
 *   it is paused in credited from that day; as the schedule resumes it, the
 *   rest of the period it resumes in charged on an invoice of its own;
 * - Add to the next invoice: resumed in the period it was paused in, the
 *   rest of it charged on its next invoice;
 * - in arrears: nothing credited - the period paused in billed as it ends
 *   for its days not paused - and the rest of a period begun while paused
 *   charged as it resumes;
 * - paused on a period's first day, invoiced that morning: the whole of it
 *   credited;
 * - cancelled while paused - nothing more credited - and after it resumed:
 *   the days charged as it resumed credited from their invoice;
 * - paused again while a charge waits for its next invoice: cut short;
 * - what is refused.
 */
class CustomerSubscriptionPauseProrateTest extends TestCase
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
            'code' => 'PRO', 'name' => 'Prorated', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active',
            'proration' => 'immediate',
            'lines'     => [
                ['item_id' => $this->support->id, 'billing_model' => 'fixed', 'quantity' => '2', 'unit_price' => '50'],
                ['item_id' => $this->seat->id, 'billing_model' => 'per_unit', 'quantity' => '5', 'unit_price' => '10'],
            ],
            ...$fields,
        ])->assertCreated()->json('data');
    }

    /** Karim on $plan from today, anchored on it, 8 seats - $180.00 a month - activated at once and issued automatically: as $fields say otherwise. */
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

    /** Paused - or what that would do - for a customer travelling, with a prorated adjustment, its access kept, resumed by hand: as $data says otherwise. */
    private function pause(array $subscription, array $data = [], bool $preview = false): TestResponse
    {
        return $this->postJson(self::SUBSCRIPTIONS."/{$subscription['id']}/pause".($preview ? '/preview' : ''), ['reason' => 'Customer travelling', 'billing' => 'prorate', 'access' => 'keep', 'resumes_on' => null, ...$data]);
    }

    private function resume(array $subscription): TestResponse
    {
        return $this->deleteJson(self::SUBSCRIPTIONS."/{$subscription['id']}/pause");
    }

    private function cancel(array $subscription, array $data = [], bool $preview = false): TestResponse
    {
        return $this->postJson(self::SUBSCRIPTIONS."/{$subscription['id']}/cancellation".($preview ? '/preview' : ''), ['reason' => 'Chose another provider', 'requested_by' => 'customer', 'when' => 'now', ...$data]);
    }

    private function periodOf(array $subscription, int $number): ?CustomerSubscriptionPeriod
    {
        return CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $subscription['id'])->where('kind', 'period')->where('sequence', $number - 1)->first();
    }

    /** Its rows of kind resume - the rest of a period charged as it resumed, on an invoice of its own. */
    private function resumedOf(array $subscription): array
    {
        return CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $subscription['id'])->where('kind', 'resume')->orderBy('id')->get()->all();
    }

    private function pauseOf(array $subscription): CustomerSubscriptionPause
    {
        return CustomerSubscriptionPause::query()->where('customer_subscription_id', $subscription['id'])->latest('id')->firstOrFail();
    }

    private function creditNotes(): array
    {
        return SalesDocument::query()->where('type', DocumentType::CreditNote->value)->orderBy('id')->get()->all();
    }

    /** Its invoice's lines as [what they bill, unit price, words]. */
    private function linesOf(SalesDocument $invoice): array
    {
        return $invoice->lines()->orderBy('sort_order')->orderBy('id')->get()->map(fn ($line) => [$line->customer_subscription_charge, (string) $line->unit_price, (string) $line->description])->all();
    }

    private function shown(array $subscription): array
    {
        return $this->getJson(self::SUBSCRIPTIONS."/{$subscription['id']}")->assertOk()->json('data');
    }

    private function member(array $permissions): User
    {
        $user = User::factory()->create();
        $role = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => Permissions::expand($permissions)]);
        $this->business->members()->create(['user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);

        return $user;
    }

    public function test_in_advance_its_days_from_the_pause_are_credited_and_the_rest_of_the_period_it_resumes_in_is_charged_on_an_invoice_of_its_own(): void
    {
        $sub = $this->subscribe($this->plan());
        $this->runSchedule('Billed 1 period.');
        $january = $this->periodOf($sub, 1)->invoice;
        $this->travelToDay('2027-01-10');

        // Shown first: 22 of January's 31 days credited now; February not billed; resumed on 20 Feb, its last 9 days charged then.
        $preview = $this->pause($sub, ['resumes_on' => '2027-02-20'], true)->assertOk()->json('data');
        $this->assertSame(['from' => '2027-02-01', 'until' => '2027-02-28', 'periods' => 1], $preview['not_billed']);
        $this->assertSame('2027-03-01', $preview['next_invoice']['starts_on']);
        $this->assertSame(['reference' => 'SUB-00001/1', 'days' => 22, 'of_days' => 31, 'ends_on' => '2027-01-31', 'invoice' => $january->number, 'amount' => '127.76'], $preview['adjustment']['credit']);
        $this->assertSame(['reference' => 'SUB-00001/2', 'from' => '2027-02-20', 'until' => '2027-02-28', 'days' => 9, 'of_days' => 28, 'amount' => '57.86'], $preview['adjustment']['charge']);
        $this->assertSame([null, null, null, 'immediate'], [$preview['adjustment']['not_credited'], $preview['adjustment']['cut'], $preview['adjustment']['kept'], $preview['adjustment']['charged']]);
        $this->assertSame([], $this->creditNotes());

        $paused = $this->pause($sub, ['resumes_on' => '2027-02-20'])->assertOk()->json('data');
        [$note] = $this->creditNotes();
        $this->assertSame(['issued', $january->id, '127.76'], [$note->status->value, $note->source_id, (string) $note->subtotal]);
        $this->assertSame(['id' => $note->id, 'number' => $note->number], $paused['pause']['credit_note']);
        $this->assertSame($note->id, $this->pauseOf($sub)->credit_note_id);
        $this->assertStringContainsString("Paused: 22 of 31 days, 10 Jan 2027 to 31 Jan 2027\nSUB-00001: paused", (string) $note->lines()->first()->description);
        $this->assertSame("Customer travelling - its billing stopped, with a prorated adjustment, its service access kept, to resume on 20 Feb 2027 - 22 of the 31 days of SUB-00001/1 credited on {$note->number}.", $paused['history'][0]['note']);
        $this->assertTrue(ActivityLog::query()->where('description', "Paused subscription SUB-00001, its billing stopped, with a prorated adjustment, its service access kept, to resume on 20 Feb 2027 - 22 of the 31 days of SUB-00001/1 credited on {$note->number}: Customer travelling")->exists());

        // February begins while it is paused: not billed.
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 0 periods.');
        $this->assertSame('paused', $this->periodOf($sub, 2)->status);

        // The schedule resumes it on its day: 9 of February's 28 days on an invoice of their own.
        $this->travelToDay('2027-02-20');
        $this->runSchedule('Billed 0 periods.');
        [$resumed] = $this->resumedOf($sub);
        $this->assertSame(['invoiced', '2027-02-20', '2027-02-28', '2027-02-20', 'issued', '57.86'], [
            $resumed->status, $resumed->starts_on->toDateString(), $resumed->ends_on->toDateString(), $resumed->bill_on->toDateString(), $resumed->invoice->status->value, (string) $resumed->invoice->grand_total,
        ]);
        $this->assertSame([
            ['resume', '32.14', "9 of 28 days of USD 100.00 monthly\nSUB-00001/2: resumed, 20 Feb 2027 to 28 Feb 2027"],
            ['resume', '25.72', "9 of 28 days of 8 at USD 10.00, USD 80.00 monthly\nSUB-00001/2: resumed, 20 Feb 2027 to 28 Feb 2027"],
        ], $this->linesOf($resumed->invoice));
        $this->assertStringContainsString("SUB-00001's days as it resumed (SUB-00001/Resumed), prorated: 20 Feb 2027 to 28 Feb 2027", (string) $resumed->invoice->internal_notes);
        $pause = $this->pauseOf($sub);
        $this->assertSame([1, '2027-02-20', '2027-02-28', 9, 28, $resumed->id], [$pause->charge_sequence, $pause->charge_from->toDateString(), $pause->charge_until->toDateString(), $pause->charge_days, $pause->charge_of_days, $pause->charge_period_id]);

        $shown = $this->shown($sub);
        $this->assertSame(['active', '2027-03-01', null], [$shown['status'], $shown['schedule']['next_invoice_date'], $shown['schedule']['resume_charge']]);
        $this->assertSame("Not billed while it was paused: 1 billing period. 9 of the 28 days of SUB-00001/2, 20 Feb 2027 to 28 Feb 2027, charged on {$resumed->invoice->number} (SUB-00001/Resumed).", collect($shown['history'])->firstWhere('event', 'resumed')['note']);
        $this->assertContains(['resume', null], array_map(fn (array $row) => [$row['kind'], $row['number']], $this->getJson(self::SUBSCRIPTIONS."/{$sub['id']}/invoices")->assertOk()->json('data')));

        // March billed whole, as before.
        $this->travelToDay('2027-03-01');
        $this->runSchedule('Billed 1 period.');
        $this->assertSame('180.00', (string) $this->periodOf($sub, 3)->invoice->grand_total);
    }

    public function test_added_to_the_next_invoice_the_rest_of_the_period_it_was_paused_in_is_charged_with_its_next_period(): void
    {
        $sub = $this->subscribe($this->plan(['proration' => 'next_invoice']));
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-01-10');
        $this->pause($sub)->assertOk();
        $this->assertCount(1, $this->creditNotes());

        // Resumed by hand within January: its last 12 days wait for February's invoice.
        $this->travelToDay('2027-01-20');
        $resumed = $this->resume($sub)->assertOk()->json('data');
        $this->assertSame(['reference' => 'SUB-00001/1', 'from' => '2027-01-20', 'until' => '2027-01-31', 'days' => 12, 'of_days' => 31, 'amount' => '69.68'], $resumed['schedule']['resume_charge']);
        $this->assertSame('12 of the 31 days of SUB-00001/1, 20 Jan 2027 to 31 Jan 2027, charged on its next invoice.', $resumed['history'][0]['note']);
        $this->assertSame([], $this->resumedOf($sub));
        $this->assertTrue(ActivityLog::query()->where('description', 'Resumed subscription SUB-00001 - 12 of the 31 days of SUB-00001/1, 20 Jan 2027 to 31 Jan 2027, charged on its next invoice')->exists());

        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 1 period.');
        $february = $this->periodOf($sub, 2);
        $this->assertSame('249.68', (string) $february->invoice->grand_total);
        $this->assertSame(['period', 'period', 'resume', 'resume'], array_column($this->linesOf($february->invoice), 0));
        $this->assertSame($february->id, $this->pauseOf($sub)->charge_period_id);
        $this->assertNull($this->shown($sub)['schedule']['resume_charge']);

        // Billed once: March's invoice is its period alone.
        $this->travelToDay('2027-03-01');
        $this->runSchedule('Billed 1 period.');
        $this->assertSame('180.00', (string) $this->periodOf($sub, 3)->invoice->grand_total);
    }

    public function test_in_arrears_the_period_paused_in_is_billed_as_it_ends_for_its_days_not_paused(): void
    {
        $plan  = $this->plan(['timing' => 'arrears']);
        $away  = $this->subscribe($plan);
        $short = $this->subscribe($plan);
        $this->travelToDay('2027-01-10');

        // Nothing credited, so nothing asks for Process Credits and Refunds: January billed as it ends for its 9 days not paused.
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.pause']));
        $preview = $this->pause($away, [], true)->assertOk()->json('data');
        $this->assertSame(['credit' => null, 'not_credited' => null, 'cut' => null, 'kept' => ['reference' => 'SUB-00001/1', 'ends_on' => '2027-01-31', 'days' => 9, 'of_days' => 31], 'charge' => null, 'charged' => 'immediate'], $preview['adjustment']);
        $this->pause($away)->assertOk();
        $this->pause($short, ['resumes_on' => '2027-01-20'])->assertOk();
        Sanctum::actingAs($this->user);
        $this->assertSame([], $this->creditNotes());

        // Resumed within January: nothing charged - January billed for its days not paused.
        $this->travelToDay('2027-01-20');
        $this->runSchedule('Billed 0 periods.');
        $this->assertSame([[], 'active'], [$this->resumedOf($short), CustomerSubscription::query()->findOrFail($short['id'])->status]);

        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 2 periods.');
        $this->assertSame(['52.26', '121.94'], [(string) $this->periodOf($away, 1)->invoice->grand_total, (string) $this->periodOf($short, 1)->invoice->grand_total]);
        $this->assertSame(['period', '29.03', "9 of 31 days of USD 100.00 monthly\nSUB-00001/1: 01 Jan 2027 to 31 Jan 2027, paused 10 Jan 2027 to 31 Jan 2027"], $this->linesOf($this->periodOf($away, 1)->invoice)[0]);
        $this->assertStringContainsString('SUB-00002/1: 01 Jan 2027 to 31 Jan 2027, paused 10 Jan 2027 to 19 Jan 2027', $this->linesOf($this->periodOf($short, 1)->invoice)[0][2]);
        $this->assertSame('paused', $this->periodOf($away, 2)->status);

        // Resumed in February, begun while it was paused: its last 14 days charged at once.
        $this->travelToDay('2027-02-15');
        $this->resume($away)->assertOk();
        [$resumed] = $this->resumedOf($away);
        $this->assertSame(['2027-02-15', '2027-02-28', '90.00'], [$resumed->starts_on->toDateString(), $resumed->ends_on->toDateString(), (string) $resumed->invoice->grand_total]);

        // March billed as it ends, whole; February is not billed again.
        $this->travelToDay('2027-03-01');
        $this->runSchedule('Billed 1 period.');
        $this->assertSame('180.00', (string) $this->periodOf($short, 2)->invoice->grand_total);
        $this->assertSame(['paused', null], [$this->periodOf($away, 2)->status, $this->periodOf($away, 3)]);
    }

    public function test_paused_on_a_periods_first_day_invoiced_that_morning_the_whole_of_it_is_credited(): void
    {
        $sub = $this->subscribe($this->plan());
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 1 period.');

        $preview = $this->pause($sub, [], true)->assertOk()->json('data');
        $this->assertSame(['SUB-00001/2', 28, 28, '180.00'], [$preview['adjustment']['credit']['reference'], $preview['adjustment']['credit']['days'], $preview['adjustment']['credit']['of_days'], $preview['adjustment']['credit']['amount']]);
        $this->pause($sub)->assertOk();
        [$note] = $this->creditNotes();
        $this->assertSame([$this->periodOf($sub, 2)->sales_document_id, '180.00'], [$note->source_id, (string) $note->subtotal]);

        // Resumed by hand in February: its last 14 days charged at once.
        $this->travelToDay('2027-02-15');
        $this->resume($sub)->assertOk();
        [$resumed] = $this->resumedOf($sub);
        $this->assertSame(['2027-02-15', '2027-02-28', '90.00'], [$resumed->starts_on->toDateString(), $resumed->ends_on->toDateString(), (string) $resumed->invoice->grand_total]);
    }

    public function test_cancelled_while_paused_nothing_more_is_credited_and_once_resumed_the_days_charged_are_credited_from_their_invoice(): void
    {
        $plan  = $this->plan();
        $paused = $this->subscribe($plan);
        $back  = $this->subscribe($plan);
        $this->runSchedule('Billed 2 periods.');
        $this->travelToDay('2027-01-10');
        $this->pause($paused)->assertOk();
        $this->pause($back, ['resumes_on' => '2027-02-20'])->assertOk();
        $this->assertCount(2, $this->creditNotes());

        // Paused: its days from the pause credited then - nothing more is.
        $this->travelToDay('2027-01-15');
        $preview = $this->cancel($paused, [], true)->assertOk()->json('data');
        $this->assertSame([null, 'paused'], [$preview['credit'], $preview['not_offered']]);
        $this->cancel($paused)->assertOk();
        $this->assertSame(['cancelled', 2], [CustomerSubscription::query()->findOrFail($paused['id'])->status, count($this->creditNotes())]);

        // Resumed on 20 Feb, its last 9 days charged; cancelled on 25 Feb - 4 of those 9 credited from their invoice.
        $this->travelToDay('2027-02-20');
        $this->runSchedule('Billed 0 periods.');
        [$resumed] = $this->resumedOf($back);
        $this->travelToDay('2027-02-25');
        $preview = $this->cancel($back, [], true)->assertOk()->json('data');
        $this->assertSame(['SUB-00002/2', 4, 9, $resumed->invoice->number, '25.71'], [$preview['credit']['reference'], $preview['credit']['days'], $preview['credit']['of_days'], $preview['credit']['invoice'], $preview['credit']['amount']]);
        $this->cancel($back)->assertOk();
        $note = $this->creditNotes()[2];
        $this->assertSame([$resumed->sales_document_id, '25.71'], [$note->source_id, (string) $note->subtotal]);
        $this->assertStringContainsString("Unused: 4 of 9 days, 25 Feb 2027 to 28 Feb 2027\nSUB-00002: cancelled", (string) $note->lines()->first()->description);
    }

    public function test_paused_again_while_a_charge_waits_for_its_next_invoice_the_charge_is_cut_short(): void
    {
        $sub = $this->subscribe($this->plan(['proration' => 'next_invoice']));
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-01-10');
        $this->pause($sub)->assertOk();
        $this->travelToDay('2027-01-20');
        $this->resume($sub)->assertOk();

        // Its last 12 days of January wait; paused again on 25 Jan, the 5 days from 20 Jan are all it is charged - nothing more credited.
        $this->travelToDay('2027-01-25');
        $preview = $this->pause($sub, [], true)->assertOk()->json('data');
        $this->assertSame([null, ['until' => '2027-01-24', 'days' => 5]], [$preview['adjustment']['credit'], $preview['adjustment']['cut']]);
        $paused = $this->pause($sub)->assertOk()->json('data');
        $this->assertStringEndsWith(' - the charge waiting for its next invoice now ends on 24 Jan 2027.', $paused['history'][0]['note']);
        $this->assertCount(1, $this->creditNotes());
        $this->assertSame(['until' => '2027-01-24', 'days' => 5], ['until' => CustomerSubscriptionPause::query()->orderBy('id')->first()->charge_until->toDateString(), 'days' => CustomerSubscriptionPause::query()->orderBy('id')->first()->charge_days]);

        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 0 periods.');

        // Resumed on 10 Feb: February's last 19 days wait too - both billed with March.
        $this->travelToDay('2027-02-10');
        $this->resume($sub)->assertOk();
        $this->travelToDay('2027-03-01');
        $this->runSchedule('Billed 1 period.');
        $march = $this->periodOf($sub, 3)->invoice;
        $this->assertSame('331.17', (string) $march->grand_total);
        $this->assertSame(['period', 'period', 'resume', 'resume', 'resume', 'resume'], array_column($this->linesOf($march), 0));
    }

    public function test_what_is_refused(): void
    {
        $flat  = $this->subscribe($this->plan(['code' => 'FLT', 'proration' => 'none']));
        $plan  = $this->plan();
        $draft = $this->subscribe($plan, ['invoice_method' => 'draft']);
        $sub   = $this->subscribe($plan);
        $this->runSchedule('Billed 3 periods.');
        $this->travelToDay('2027-01-10');

        // A plan that does not prorate.
        $this->pause($flat)->assertStatus(422)
            ->assertJsonPath('errors.billing.0', 'Its plan does not charge or credit part of a billing period: stop its billing meanwhile, or extend its term.');

        // Its invoice a draft for review: it cannot be credited yet.
        $this->pause($draft)->assertStatus(422)
            ->assertJsonPath('errors.billing.0', "SUB-00002/1's invoice is a draft for review: issue it in Sales first, to credit its days from the pause. Or stop its billing meanwhile.");

        // Crediting needs Process Credits and Refunds.
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.pause']));
        $this->pause($sub)->assertStatus(422)
            ->assertJsonPath('errors.billing.0', 'Crediting its days from today needs Process Credits and Refunds: stop its billing meanwhile instead.');
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.pause', 'subscriptions.credits.process']));
        $this->pause($sub)->assertOk();

        $this->assertSame(['active', 'active', 'paused'], CustomerSubscription::query()->orderBy('id')->pluck('status')->all());
        $this->assertCount(1, $this->creditNotes());
    }
}
