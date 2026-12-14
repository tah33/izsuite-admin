<?php

namespace Tests\Feature;

use App\Enums\SalesDocumentStatus;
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
 * Doc 20 Phase E2a: an active subscription paused and resumed (section
 * 20.20):
 *
 * - its billing stopped: each period that begins while it is paused kept as
 *   not billed - shown first - its invoices issued before left payable, and
 *   resumed by the schedule on its day, billed from then;
 * - its billing continued: invoiced as before, resumed by hand;
 * - resumed by hand within a period begun while paused - not billed - and on
 *   the day a period begins: that one billed after all;
 * - billed in arrears: its period begun before the pause billed as it ends;
 * - cancelled at once while paused; combined invoices left to the others;
 * - what is refused.
 */
class CustomerSubscriptionPauseTest extends TestCase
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
            'code' => 'PAU', 'name' => 'Pausable', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active',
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

    /** Paused - or what that would do - for a customer travelling, its billing stopped, its access kept, resumed by hand: as $data says otherwise. */
    private function pause(array $subscription, array $data = [], bool $preview = false): TestResponse
    {
        return $this->postJson(self::SUBSCRIPTIONS."/{$subscription['id']}/pause".($preview ? '/preview' : ''), ['reason' => 'Customer travelling', 'billing' => 'stop', 'access' => 'keep', 'resumes_on' => null, ...$data]);
    }

    private function resume(array $subscription): TestResponse
    {
        return $this->deleteJson(self::SUBSCRIPTIONS."/{$subscription['id']}/pause");
    }

    private function member(array $permissions): User
    {
        $user = User::factory()->create();
        $role = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => Permissions::expand($permissions)]);
        $this->business->members()->create(['user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);

        return $user;
    }

    private function periodOf(array $subscription, int $number): ?CustomerSubscriptionPeriod
    {
        return CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $subscription['id'])->where('kind', 'period')->where('sequence', $number - 1)->first();
    }

    private function stored(array $subscription): CustomerSubscription
    {
        return CustomerSubscription::query()->findOrFail($subscription['id']);
    }

    public function test_its_billing_stopped_no_period_begun_while_paused_is_billed_and_the_schedule_resumes_it_on_its_day(): void
    {
        $sub = $this->subscribe($this->plan());
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-01-16');

        // Shown first: February and March begin while it is paused, April is its next invoice - nothing kept.
        $preview = $this->pause($sub, ['resumes_on' => '2027-03-10'], true)->assertOk()->json('data');
        $this->assertSame([
            'paused_on' => '2027-01-16', 'resumes_on' => '2027-03-10', 'billing' => 'stop', 'access' => 'keep', 'still_billed' => null,
            'not_billed' => ['from' => '2027-02-01', 'until' => '2027-03-31', 'periods' => 2], 'extended' => null,
            'next_invoice' => ['starts_on' => '2027-04-01', 'ends_on' => '2027-04-30', 'bill_on' => '2027-04-01'], 'adjustment' => null,
        ], $preview);
        $this->assertSame(['active', 0, 0], [$this->stored($sub)->status, CustomerSubscriptionPause::query()->count(), ActivityLog::query()->where('description', 'like', '%pause/preview%')->count()]);

        // Under Pause and Resume only.
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.view', 'subscriptions.subscriptions.edit']));
        $this->pause($sub, [], true)->assertForbidden();
        $this->pause($sub)->assertForbidden();
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.pause']));
        $this->pause($sub, [], true)->assertOk();
        Sanctum::actingAs($this->user);

        $paused = $this->pause($sub, ['resumes_on' => '2027-03-10'])->assertOk()->assertJsonPath('message', 'Subscription SUB-00001 paused.')->json('data');
        $this->assertSame(['paused', true], [$paused['status'], $paused['schedule']['next_held']]);
        $this->assertSame(['paused_on' => '2027-01-16', 'resumes_on' => '2027-03-10', 'reason' => 'Customer travelling', 'billing' => 'stop', 'access' => 'keep'], array_intersect_key($paused['pause'], array_flip(['paused_on', 'resumes_on', 'reason', 'billing', 'access'])));
        $this->assertNotNull($paused['pause']['paused_by']);
        $this->assertSame(['paused', 'active', 'paused', 'Customer travelling - its billing stopped, its service access kept, to resume on 10 Mar 2027'], [
            $paused['history'][0]['event'], $paused['history'][0]['from_status'], $paused['history'][0]['to_status'], $paused['history'][0]['note'],
        ]);
        $this->assertTrue(ActivityLog::query()->where('description', 'Paused subscription SUB-00001, its billing stopped, its service access kept, to resume on 10 Mar 2027: Customer travelling')->exists());
        $this->getJson(self::SUBSCRIPTIONS.'?status=paused')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.pause', ['billing' => 'stop', 'resumes_on' => '2027-03-10']);

        // While it is paused: nothing invoiced by hand, nor changed, nor its cancellation scheduled; its January invoice stays payable.
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/invoice-now")->assertStatus(409)
            ->assertJsonPath('message', 'SUB-00001 is paused, its billing stopped: no period that begins while it is paused is invoiced. Resume it first.');
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/changes/preview", ['lines' => [['plan_position' => 1, 'quantity' => '9']], 'effective' => 'now'])->assertStatus(409)
            ->assertJsonPath('message', 'SUB-00001 is paused: resume it first, to change it.');
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/cancellation", ['when' => 'period_end', 'reason' => 'Gone', 'requested_by' => 'customer'])->assertStatus(409)
            ->assertJsonPath('message', 'SUB-00001 is paused: resume it first, to schedule its cancellation - or cancel it at once.');
        $this->pause($sub)->assertStatus(409)->assertJsonPath('message', 'SUB-00001 is paused already.');
        $this->assertSame(SalesDocumentStatus::Issued, $this->periodOf($sub, 1)->invoice->status);

        // February and March kept as not billed as each begins - never invoiced, again or by hand.
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 0 periods.');
        $february = $this->periodOf($sub, 2);
        $this->assertSame(['paused', null], [$february->status, $february->sales_document_id]);
        $this->assertTrue(ActivityLog::query()->where('description', 'Not billed: subscription SUB-00001/2 (01 Feb 2027 to 28 Feb 2027) began while it was paused, its billing stopped')->exists());
        $this->getJson('/api/v1/subscriptions/recurring-invoices?status=paused')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'paused');
        $this->postJson("/api/v1/subscriptions/recurring-invoices/{$february->id}/invoice-again")->assertStatus(409)
            ->assertJsonPath('message', 'SUB-00001/2 is not billed: it began while SUB-00001 was paused, its billing stopped.');
        $this->travelToDay('2027-03-01');
        $this->runSchedule('Billed 0 periods.');
        $this->assertSame('paused', $this->periodOf($sub, 3)->status);

        // Its day to resume brought forward - not to today.
        $this->patchJson(self::SUBSCRIPTIONS."/{$sub['id']}/pause", ['resumes_on' => '2027-03-01'])->assertStatus(422)
            ->assertJsonPath('errors.resumes_on.0', 'Choose a day after today, within a year - or leave it blank, to resume it by hand.');
        $this->patchJson(self::SUBSCRIPTIONS."/{$sub['id']}/pause", ['resumes_on' => '2027-03-05'])->assertOk()
            ->assertJsonPath('message', 'Subscription SUB-00001 resumes on 05 Mar 2027.')->assertJsonPath('data.pause.resumes_on', '2027-03-05');

        // Not before its day; on it, resumed by the schedule - its next invoice April's.
        $this->travelToDay('2027-03-04');
        $this->runSchedule('Billed 0 periods.');
        $this->assertSame('paused', $this->stored($sub)->status);
        $this->travelToDay('2027-03-05');
        $this->runSchedule('Billed 0 periods.');
        $resumed = $this->getJson(self::SUBSCRIPTIONS."/{$sub['id']}")->assertOk()->json('data');
        $this->assertSame(['active', null, '2027-04-01'], [$resumed['status'], $resumed['pause'], $resumed['schedule']['next_invoice_date']]);
        $this->assertSame(['resumed', 'paused', '2027-03-05', 'Not billed while it was paused: 2 billing periods.', null], [
            ...(fn (array $entry) => [$entry['event'], $entry['from_status'], $entry['effective_on'], $entry['note'], $entry['by']])(collect($resumed['history'])->firstWhere('event', 'resumed')),
        ]);
        $pause = CustomerSubscriptionPause::query()->sole();
        $this->assertSame(['2027-03-05', null], [$pause->resumed_on->toDateString(), $pause->resumed_by]);
        $this->assertTrue(ActivityLog::query()->where('description', 'Subscription SUB-00001 resumed on 05 Mar 2027, as expected - 2 billing periods not billed while it was paused')->exists());

        $this->travelToDay('2027-04-01');
        $this->runSchedule('Billed 1 period.');
        $this->assertSame(['invoiced', 2], [$this->periodOf($sub, 4)->status, SalesDocument::query()->count()]);
    }

    public function test_its_billing_continued_it_is_invoiced_as_before_and_resumed_by_hand(): void
    {
        $sub = $this->subscribe($this->plan());
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-01-16');

        $preview = $this->pause($sub, ['billing' => 'continue', 'access' => 'suspend'], true)->assertOk()->json('data');
        $this->assertSame([null, null, ['starts_on' => '2027-02-01', 'ends_on' => '2027-02-28', 'bill_on' => '2027-02-01']], [$preview['still_billed'], $preview['not_billed'], $preview['next_invoice']]);

        $paused = $this->pause($sub, ['billing' => 'continue', 'access' => 'suspend'])->assertOk()->json('data');
        $this->assertSame(['continue', 'suspend', null], [$paused['pause']['billing'], $paused['pause']['access'], $paused['pause']['resumes_on']]);
        $this->assertSame(['Customer travelling - its billing continued, its service access suspended, to be resumed by hand', false], [$paused['history'][0]['note'], $paused['schedule']['next_held']]);

        // Invoiced as before while it is paused.
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 1 period.');
        $this->assertSame('invoiced', $this->periodOf($sub, 2)->status);

        // Resumed by hand - under Pause and Resume.
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.edit']));
        $this->resume($sub)->assertForbidden();
        Sanctum::actingAs($this->user);
        $this->travelToDay('2027-02-10');
        $resumed = $this->resume($sub)->assertOk()->assertJsonPath('message', 'Subscription SUB-00001 resumed.')->json('data');
        $this->assertSame(['active', null, 'resumed', '2027-02-10', null], [$resumed['status'], $resumed['pause'], $resumed['history'][0]['event'], $resumed['history'][0]['effective_on'], $resumed['history'][0]['note']]);
        $this->assertNotNull($resumed['history'][0]['by']);
        $this->assertTrue(ActivityLog::query()->where('description', 'Resumed subscription SUB-00001')->exists());

        $this->resume($sub)->assertStatus(409)->assertJsonPath('message', 'SUB-00001 is not paused.');
        $this->patchJson(self::SUBSCRIPTIONS."/{$sub['id']}/pause", ['resumes_on' => '2027-03-01'])->assertStatus(409)->assertJsonPath('message', 'SUB-00001 is not paused.');

        // Paused again: its pauses kept, each its own.
        $this->pause($sub, ['reason' => 'Renovating'])->assertOk();
        $this->assertSame(2, CustomerSubscriptionPause::query()->count());
    }

    public function test_resumed_by_hand_within_a_period_begun_while_paused_and_on_the_day_a_period_begins(): void
    {
        $sub = $this->subscribe($this->plan());
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-01-16');

        // Resumed by hand: shown as until then.
        $this->assertSame(['from' => '2027-02-01', 'until' => null, 'periods' => null], $this->pause($sub, [], true)->json('data.not_billed'));
        $this->pause($sub)->assertOk();

        // February began while it was paused: not billed, though it is resumed within it. March is.
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 0 periods.');
        $this->travelToDay('2027-02-10');
        $resumed = $this->resume($sub)->assertOk()->json('data');
        $this->assertSame(['active', 'Not billed while it was paused: 1 billing period.'], [$resumed['status'], $resumed['history'][0]['note']]);
        $this->assertSame('2027-03-01', $this->stored($sub)->next_invoice_date->toDateString());
        $this->assertTrue(ActivityLog::query()->where('description', 'Resumed subscription SUB-00001 - 1 billing period not billed while it was paused')->exists());
        $this->travelToDay('2027-03-01');
        $this->runSchedule('Billed 1 period.');
        $this->assertSame(['invoiced', 'paused'], [$this->periodOf($sub, 3)->status, $this->periodOf($sub, 2)->status]);

        // Paused again; April begins while it is paused - but it is resumed that day: April is billed after all.
        $this->travelToDay('2027-03-20');
        $this->pause($sub)->assertOk();
        $this->travelToDay('2027-04-01');
        $this->runSchedule('Billed 0 periods.');
        $this->assertSame('paused', $this->periodOf($sub, 4)->status);
        $this->assertNull($this->resume($sub)->assertOk()->json('data.history.0.note'));
        $this->assertNull($this->periodOf($sub, 4));
        $this->assertSame('2027-04-01', $this->stored($sub)->next_invoice_date->toDateString());
        $this->runSchedule('Billed 1 period.');
        $this->assertSame('invoiced', $this->periodOf($sub, 4)->status);
    }

    public function test_billed_in_arrears_its_period_begun_before_the_pause_is_billed_as_it_ends(): void
    {
        $sub = $this->subscribe($this->plan(['timing' => 'arrears']));
        $this->travelToDay('2027-01-16');

        $preview = $this->pause($sub, [], true)->assertOk()->json('data');
        $this->assertSame([
            ['starts_on' => '2027-01-01', 'ends_on' => '2027-01-31', 'bill_on' => '2027-02-01'],
            ['from' => '2027-02-01', 'until' => null, 'periods' => null],
            null,
        ], [$preview['still_billed'], $preview['not_billed'], $preview['next_invoice']]);
        $this->assertFalse($this->pause($sub)->assertOk()->json('data.schedule.next_held'));

        // January began before it was paused: billed whole as it ends. February began while it was: not billed as it ends.
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 1 period.');
        $this->assertSame('invoiced', $this->periodOf($sub, 1)->status);
        $this->travelToDay('2027-03-01');
        $this->runSchedule('Billed 0 periods.');
        $this->assertSame('paused', $this->periodOf($sub, 2)->status);

        // Billed in arrears, it is cancelled as its period ends: resumed first.
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/cancellation", ['when' => 'now', 'reason' => 'Gone', 'requested_by' => 'customer'])->assertStatus(422)
            ->assertJsonPath('errors.when.0', 'It is billed in arrears: its period is billed whole as it ends. Resume it, then cancel it as its billing period ends.');
    }

    public function test_cancelled_at_once_while_paused_nothing_unused_in_a_period_not_billed(): void
    {
        $sub = $this->subscribe($this->plan());
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-01-16');
        $this->pause($sub)->assertOk();
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 0 periods.');
        $this->travelToDay('2027-02-10');

        $cancel = ['when' => 'now', 'reason' => 'Not coming back', 'requested_by' => 'customer'];
        $preview = $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/cancellation/preview", $cancel)->assertOk()->json('data');
        $this->assertSame([false, 'none_unused', null], [$preview['offered'], $preview['not_offered'], $preview['credit']]);

        $cancelled = $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/cancellation", $cancel)->assertOk()->json('data');
        $this->assertSame(['cancelled', null, 'cancelled', 'paused'], [$cancelled['status'], $cancelled['pause'], $cancelled['history'][0]['event'], $cancelled['history'][0]['from_status']]);
        $this->assertNull(CustomerSubscriptionPause::query()->sole()->resumed_on);

        // Never resumed: the schedule leaves it as it is.
        $this->travelToDay('2027-03-01');
        $this->runSchedule('Billed 0 periods.');
        $this->assertSame('cancelled', $this->stored($sub)->status);
    }

    public function test_a_combined_invoice_leaves_out_a_subscription_paused_its_billing_stopped(): void
    {
        $this->putJson('/api/v1/business-settings/subscriptions', ['subscription_prefix' => 'SUB-', 'default_interval_count' => 1, 'default_interval_unit' => 'month', 'default_timing' => 'advance', 'consolidate_invoices' => true])->assertOk();
        $plan  = $this->plan();
        $one   = $this->subscribe($plan);
        $two   = $this->subscribe($plan);
        $three = $this->subscribe($plan);
        $this->runSchedule('Billed 3 periods.');
        $this->assertSame(1, SalesDocument::query()->count());

        $this->travelToDay('2027-01-16');
        $this->pause($two)->assertOk();
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 2 periods.');

        $this->assertSame(2, SalesDocument::query()->count());
        $this->assertSame($this->periodOf($one, 2)->sales_document_id, $this->periodOf($three, 2)->sales_document_id);
        $this->assertSame(['paused', null], [$this->periodOf($two, 2)->status, $this->periodOf($two, 2)->sales_document_id]);
    }

    public function test_what_is_refused(): void
    {
        $plan = $this->plan(['trial_days' => 14]);

        // Not in its trial, nor a draft.
        $trial = $this->subscribe($plan, ['trial_end_date' => '2027-01-15', 'anchor_date' => '2027-01-15']);
        $this->pause($trial)->assertStatus(409)->assertJsonPath('message', 'SUB-00001 is in its trial: it can be paused once it is active.');
        $draft = $this->subscribe($plan, ['status' => 'draft']);
        $this->pause($draft)->assertStatus(409)->assertJsonPath('message', 'SUB-00002 is a draft: it can be paused once it is active.');

        // Its billing stopped, not before its first period has begun - it carries its partial days and one-time charges. Continued, it may be.
        $later = $this->subscribe($plan, ['start_date' => '2027-01-10', 'anchor_date' => '2027-01-10']);
        $this->pause($later)->assertStatus(422)->assertJsonPath('errors.billing.0', 'Its first billing period begins on 10 Jan 2027, billed with its partial days and one-time charges: pause it once it has begun, or continue its billing meanwhile.');
        $this->pause($later, ['billing' => 'continue'], true)->assertOk();

        $sub = $this->subscribe($plan);
        $this->runSchedule('Billed 1 period.');

        // What it is asked.
        $this->pause($sub, ['reason' => ''])->assertStatus(422)->assertJsonPath('errors.reason.0', 'Say why it is paused.');
        $this->pause($sub, ['billing' => 'skip', 'access' => 'none'])->assertStatus(422)->assertJsonValidationErrors(['billing', 'access']);
        $this->pause($sub, ['resumes_on' => '2027-01-01'])->assertStatus(422)->assertJsonPath('errors.resumes_on.0', 'Choose a day after today, within a year - or leave it blank, to resume it by hand.');
        $this->pause($sub, ['resumes_on' => '2028-01-02'])->assertStatus(422)->assertJsonValidationErrors(['resumes_on']);
        $this->pause($sub, ['resumes_on' => '2028-01-01'], true)->assertOk();

        // Not with a change waiting for its renewal, nor to be cancelled.
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/changes", ['lines' => [['plan_position' => 1, 'quantity' => '3']], 'effective' => 'renewal'])->assertOk();
        $this->pause($sub)->assertStatus(409)->assertJsonPath('message', 'SUB-00004 has change 1 waiting for 01 Feb 2027: cancel it first, to pause it.');
        $change = $this->getJson(self::SUBSCRIPTIONS."/{$sub['id']}")->json('data.changes.0.id');
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/changes/{$change}/cancel")->assertOk();
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/cancellation", ['when' => 'period_end', 'reason' => 'Gone', 'requested_by' => 'customer'])->assertOk();
        $this->pause($sub)->assertStatus(409)->assertJsonPath('message', 'SUB-00004 is to be cancelled on 01 Feb 2027: keep it first, to pause it.');

        // Nor once it has ended - and only a paused one is resumed.
        $this->deleteJson(self::SUBSCRIPTIONS."/{$sub['id']}/cancellation")->assertOk();
        $this->resume($sub)->assertStatus(409)->assertJsonPath('message', 'SUB-00004 is not paused.');
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/cancellation", ['when' => 'now', 'reason' => 'Gone', 'requested_by' => 'customer', 'credit' => false])->assertOk();
        $this->pause($sub)->assertStatus(409)->assertJsonPath('message', 'SUB-00004 has ended: it is kept as it was.');
    }
}
