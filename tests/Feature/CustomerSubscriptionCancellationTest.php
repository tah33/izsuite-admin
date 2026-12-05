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
 * Doc 20 Phase E1: an active subscription cancelled (section 20.22):
 *
 * - at once - its unused days credited on a credit note of its period's
 *   invoice where its plan prorates and it is asked for - shown first;
 * - as its billing period ends, or on a day chosen: Cancellation Scheduled,
 *   billed until then, kept after all, or cancelled by the schedule on its
 *   day - a day within a period crediting its days from then;
 * - billed in arrears, as its period ends alone, after its last invoice;
 * - what is refused.
 */
class CustomerSubscriptionCancellationTest extends TestCase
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
            'code' => 'CAN', 'name' => 'Cancellable', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active',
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

    private function cancel(array $subscription, array $data, bool $preview = false): TestResponse
    {
        return $this->postJson(self::SUBSCRIPTIONS."/{$subscription['id']}/cancellation".($preview ? '/preview' : ''), ['reason' => 'Chose another provider', 'requested_by' => 'customer', ...$data]);
    }

    private function member(array $permissions): User
    {
        $user = User::factory()->create();
        $role = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => Permissions::expand($permissions)]);
        $this->business->members()->create(['user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);

        return $user;
    }

    private function invoiceOf(array $subscription, int $number): ?SalesDocument
    {
        return CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $subscription['id'])->where('kind', 'period')->where('sequence', $number - 1)->first()?->invoice;
    }

    /** Each line of the one credit note: [name, quantity, unit price]. */
    private function creditLines(): array
    {
        return SalesDocument::query()->where('type', DocumentType::CreditNote->value)->sole()->lines
            ->map(fn ($line) => [$line->name, (string) (float) $line->quantity, number_format((float) $line->unit_price, 2, '.', '')])->all();
    }

    public function test_cancelled_at_once_its_unused_days_credited_on_a_credit_note_shown_first(): void
    {
        $sub = $this->subscribe($this->plan());
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-01-16');

        // Shown first: 16 of January's 31 days unused - each unit price prorated to the cent.
        $preview = $this->cancel($sub, ['when' => 'now'], true)->assertOk()->json('data');
        $this->assertSame(['now', '2027-01-16', true, null], [$preview['when'], $preview['cancels_on'], $preview['offered'], $preview['not_offered']]);
        $this->assertSame(['reference' => 'SUB-00001/1', 'days' => 16, 'of_days' => 31, 'ends_on' => '2027-01-31', 'amount' => '92.90', 'invoice' => 'INV-00001', 'waiting' => null], $preview['credit']);
        $this->assertSame(['active', 0], [CustomerSubscription::query()->find($sub['id'])->status, ActivityLog::query()->where('description', 'like', '%cancellation/preview%')->count()]);

        // Without Cancel Immediately, not at once; without Process Credits and Refunds, not credited.
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.schedule_cancellation']));
        $this->cancel($sub, ['when' => 'now'])->assertForbidden()->assertJsonPath('message', 'Cancelling it at once needs Cancel Immediately.');
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.cancel']));
        $this->cancel($sub, ['when' => 'now'])->assertStatus(409)->assertJsonPath('message', 'Crediting its unused days needs Process Credits and Refunds: cancel it without crediting them.');
        $this->cancel($sub, ['when' => 'now', 'credit' => false], true)->assertOk()->assertJsonPath('data.credit', null)->assertJsonPath('data.offered', true);
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.view']));
        $this->cancel($sub, ['when' => 'now'], true)->assertForbidden();
        Sanctum::actingAs($this->user);

        // Cancelled: never billed again, its credit note issued of the period's own lines.
        $cancelled = $this->cancel($sub, ['when' => 'now'])->assertOk()->assertJsonPath('message', 'Subscription SUB-00001 cancelled.')->json('data');
        $this->assertSame(['cancelled', 'Chose another provider', 'customer', true, 'CN-00001', '2027-01-16', null], [
            $cancelled['status'], $cancelled['end_reason'], $cancelled['cancel_requested_by'], $cancelled['cancel_credit'], $cancelled['cancel_credit_note']['number'], $cancelled['cancels_on'], CustomerSubscription::query()->find($sub['id'])->next_invoice_date,
        ]);
        $this->assertSame(['cancelled', 'active', 'Chose another provider'], [$cancelled['history'][0]['event'], $cancelled['history'][0]['from_status'], $cancelled['history'][0]['note']]);
        $this->assertSame([['Support Hours', '2', '25.81'], ['Cloud Seat', '8', '5.16']], $this->creditLines());
        $this->assertSame('92.90', (string) SalesDocument::query()->where('type', DocumentType::CreditNote->value)->sole()->grand_total);
        $this->assertTrue(ActivityLog::query()->where('description', 'Cancelled subscription SUB-00001: Chose another provider')->exists());

        $this->cancel($sub, ['when' => 'now'])->assertStatus(409)->assertJsonPath('message', 'SUB-00001 has ended: it is kept as it was.');
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 0 periods.');
    }

    public function test_scheduled_as_its_period_ends_billed_until_then_kept_or_cancelled_on_its_day(): void
    {
        $sub = $this->subscribe($this->plan());
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-01-16');

        // A change waiting for its renewal goes with it.
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/changes", ['lines' => [['plan_position' => 1, 'quantity' => '3']], 'effective' => 'renewal'])->assertOk();

        // As its period ends: nothing of it unused.
        $preview = $this->cancel($sub, ['when' => 'period_end'], true)->assertOk()->json('data');
        $this->assertSame(['2027-02-01', false, 'none_unused', null], [$preview['cancels_on'], $preview['offered'], $preview['not_offered'], $preview['credit']]);
        $scheduled = $this->cancel($sub, ['when' => 'period_end'])->assertOk()->assertJsonPath('message', 'Subscription SUB-00001 is to be cancelled on 01 Feb 2027.')->json('data');
        $this->assertSame(['cancellation_scheduled', '2027-02-01', 'period_end', 'Chose another provider', 'cancelled'], [$scheduled['status'], $scheduled['cancels_on'], $scheduled['cancel_when'], $scheduled['cancel_reason'], CustomerSubscriptionChange::query()->sole()->status]);
        $this->assertSame(['cancellation_scheduled', 'active'], [$scheduled['history'][0]['event'], $scheduled['history'][0]['from_status']]);

        // Until then: not changed, nor cancelled again; nothing invoiced from its day.
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/changes/preview", ['lines' => [['plan_position' => 1, 'quantity' => '9']], 'effective' => 'now'])->assertStatus(409)
            ->assertJsonPath('message', 'SUB-00001 is to be cancelled on 01 Feb 2027: keep it first, to change it.');
        $this->cancel($sub, ['when' => 'now'])->assertStatus(409)->assertJsonPath('message', 'SUB-00001 is to be cancelled on 01 Feb 2027 already: keep it first, to cancel it otherwise.');
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/invoice-now")->assertStatus(409)->assertJsonPath('message', 'SUB-00001 is cancelled from 01 Feb 2027: nothing more is invoiced for it.');

        // Kept after all, then scheduled again.
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.cancel']));
        $this->deleteJson(self::SUBSCRIPTIONS."/{$sub['id']}/cancellation")->assertForbidden();
        Sanctum::actingAs($this->user);
        $kept = $this->deleteJson(self::SUBSCRIPTIONS."/{$sub['id']}/cancellation")->assertOk()->assertJsonPath('message', 'Subscription SUB-00001 kept: its cancellation withdrawn.')->json('data');
        $this->assertSame(['active', null, 'cancellation_withdrawn'], [$kept['status'], $kept['cancels_on'], $kept['history'][0]['event']]);
        $this->deleteJson(self::SUBSCRIPTIONS."/{$sub['id']}/cancellation")->assertStatus(409)->assertJsonPath('message', 'SUB-00001 is not to be cancelled.');
        $this->cancel($sub, ['when' => 'period_end', 'requested_by' => 'business', 'reason' => 'Unpaid'])->assertOk();

        // Not before its day; on it, cancelled by the schedule, February never invoiced.
        $this->travelToDay('2027-01-31');
        $this->runSchedule('Billed 0 periods.');
        $this->assertSame('cancellation_scheduled', CustomerSubscription::query()->find($sub['id'])->status);
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 0 periods.');
        $ended = $this->getJson(self::SUBSCRIPTIONS."/{$sub['id']}")->assertOk()->json('data');
        $this->assertSame(['cancelled', 'Unpaid', null, 'cancelled', 'cancellation_scheduled', null], [$ended['status'], $ended['end_reason'], $ended['ended_by'], $ended['history'][0]['event'], $ended['history'][0]['from_status'], $ended['history'][0]['by']]);
        $this->assertNull($this->invoiceOf($sub, 2));
        $this->assertTrue(ActivityLog::query()->where('description', 'Subscription SUB-00001 cancelled on 01 Feb 2027, as scheduled')->exists());
        $this->assertTrue(ActivityLog::query()->where('description', "Scheduled subscription SUB-00001's cancellation for 01 Feb 2027: Unpaid")->exists());
    }

    public function test_on_a_day_chosen_within_a_period_its_unused_days_are_credited_as_it_is_cancelled(): void
    {
        $sub = $this->subscribe($this->plan(['proration' => 'next_invoice']));
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-01-16');

        // 10 Feb, in February's period - not invoiced yet: credited as it is cancelled.
        $preview = $this->cancel($sub, ['when' => 'date', 'date' => '2027-02-10'], true)->assertOk()->json('data.credit');
        $this->assertSame(['SUB-00001/2', 19, 28, 'SUB-00001/2 is not invoiced: nothing of it is credited.'], [$preview['reference'], $preview['days'], $preview['of_days'], $preview['waiting']]);
        $this->cancel($sub, ['when' => 'date', 'date' => '2027-02-10'])->assertOk()->assertJsonPath('data.cancels_on', '2027-02-10');

        // Billed until then: February invoiced in full, then its 19 unused days of 28 credited on 10 Feb.
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 1 period.');
        $this->assertSame('cancellation_scheduled', CustomerSubscription::query()->find($sub['id'])->status);
        $this->travelToDay('2027-02-10');
        $this->runSchedule('Billed 0 periods.');
        $this->assertSame([['Support Hours', '2', '33.93'], ['Cloud Seat', '8', '6.79']], $this->creditLines());
        $note = SalesDocument::query()->where('type', DocumentType::CreditNote->value)->sole();
        $this->assertSame(['122.18', $this->invoiceOf($sub, 2)->id, $this->user->id], [(string) $note->grand_total, (int) $note->source_id, (int) $note->created_by]);
        $this->assertSame(['cancelled', $note->id], [CustomerSubscription::query()->find($sub['id'])->status, (int) CustomerSubscription::query()->find($sub['id'])->cancel_credit_note_id]);
    }

    public function test_billed_in_arrears_it_is_cancelled_as_its_period_ends_after_its_last_invoice(): void
    {
        $sub = $this->subscribe($this->plan(['timing' => 'arrears']));
        $this->runSchedule('Billed 0 periods.');
        $this->travelToDay('2027-01-16');

        foreach ([['when' => 'now'], ['when' => 'date', 'date' => '2027-01-20']] as $data) {
            $this->cancel($sub, $data, true)->assertUnprocessable()
                ->assertJsonValidationErrors(['when' => 'It is billed in arrears: its period is billed whole as it ends. Cancel it as its billing period ends.']);
        }

        $this->cancel($sub, ['when' => 'period_end'], true)->assertOk()->assertJsonPath('data.not_offered', 'arrears');
        $this->cancel($sub, ['when' => 'period_end'])->assertOk();

        // On 1 Feb, January is billed as it ends, then it is cancelled.
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 1 period.');
        $this->assertSame(['INV-00001', 'cancelled'], [$this->invoiceOf($sub, 1)->number, CustomerSubscription::query()->find($sub['id'])->status]);
    }

    public function test_what_is_refused(): void
    {
        $none   = $this->subscribe($this->plan(['code' => 'NON', 'proration' => 'none']));
        $review = $this->subscribe($this->plan(['code' => 'REV']), ['invoice_method' => 'draft']);
        $draft  = $this->subscribe($this->plan(['code' => 'DRA']), ['status' => 'draft']);
        $trial  = $this->subscribe($this->plan(['code' => 'TRI']), ['trial_end_date' => '2027-01-31', 'anchor_date' => '2027-01-31']);
        $this->runSchedule('Billed 2 periods.');
        $this->travelToDay('2027-01-16');

        // Its plan does not prorate: nothing credited.
        $this->cancel($none, ['when' => 'now'], true)->assertOk()->assertJsonPath('data.offered', false)->assertJsonPath('data.not_offered', 'policy')->assertJsonPath('data.credit', null);

        // Its period's invoice a draft for review: not credited at once.
        $this->cancel($review, ['when' => 'now'])->assertStatus(409)->assertJsonPath('message', 'SUB-00002/1\'s invoice is a draft for review: issue it in Sales first, to credit its unused days. Cancel it without crediting its unused days, or as its billing period ends.');
        $this->cancel($review, ['when' => 'now', 'credit' => false])->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.cancel_credit_note', null);

        $this->cancel($draft, ['when' => 'now'])->assertStatus(409)->assertJsonPath('message', 'SUB-00003 is a draft: delete it instead.');
        $this->cancel($trial, ['when' => 'now'])->assertStatus(409)->assertJsonPath('message', 'SUB-00004 is in its trial: cancel its trial instead.');

        // Why, by whom, and a day after today, within a year.
        $this->postJson(self::SUBSCRIPTIONS."/{$none['id']}/cancellation", ['when' => 'now'])->assertUnprocessable()
            ->assertJsonValidationErrors(['reason' => 'Say why it is cancelled.', 'requested_by' => 'Say who asked for it.']);
        $this->cancel($none, ['when' => 'date'])->assertUnprocessable()->assertJsonValidationErrors(['date' => 'Choose the day it is cancelled.']);
        $this->cancel($none, ['when' => 'date', 'date' => '2027-01-16'])->assertUnprocessable()->assertJsonValidationErrors(['date' => 'Choose a day after today, within a year.']);
        $this->cancel($none, ['when' => 'date', 'date' => '2028-01-17'])->assertUnprocessable()->assertJsonValidationErrors(['date' => 'Choose a day after today, within a year.']);
        $this->cancel($none, ['when' => 'later'])->assertUnprocessable()->assertJsonValidationErrors(['when']);
        $this->cancel($none, ['when' => 'now', 'requested_by' => 'karim'])->assertUnprocessable()->assertJsonValidationErrors(['requested_by']);
    }
}
