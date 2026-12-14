<?php

namespace Tests\Feature;

use App\Jobs\SendDocumentEmail;
use App\Mail\RecordMail;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionChange;
use App\Models\User\CustomerSubscriptionEvent;
use App\Models\User\CustomerSubscriptionPause;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\Location;
use App\Models\User\SalesDocument;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Services\Shared\BusinessCalendar;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 20 Phase G2b: dunning's rules (20.27) - a subscription Past Due so
 * many days suspended by the schedule: paused, its billing stopped and its
 * service access suspended, a change waiting for it cancelled, its customer
 * e-mailed; reinstated once none of its invoices is overdue; cancelled so
 * many days on - both never, unless the business sets them.
 */
class CustomerSubscriptionSuspensionTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const SUBSCRIPTIONS = '/api/v1/subscriptions/subscriptions';

    private const SETTINGS = '/api/v1/business-settings/subscriptions';

    private User $user;

    private Workspace $business;

    private Location $dhaka;

    private Contact $karim;

    private array $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Queue::fake([SendDocumentEmail::class]);
        Mail::fake();

        $this->offerSalesLite();
        $subscriptions = Application::create(['app_key' => 'subscriptions', 'name' => 'Subscriptions', 'family_key' => 'subscriptions', 'edition' => 'full', 'category_id' => Application::sole()->category_id, 'sort_order' => 50, 'is_active' => true, 'status' => 'available']);
        $subscriptions->packages()->attach(Package::pluck('id'));

        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD'])->save();
        $this->business->package()->associate(Package::where('key', 'premium')->sole())->save();

        $this->dhaka = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK']);
        $this->karim = $this->business->contacts()->create(['name' => 'Karim Rahman', 'role' => 'customer', 'email' => 'karim@example.test', 'customer_payment_terms' => 7]);
        $support     = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Support Hours', 'unit' => 'Hour', 'sale_price' => '50.00']);
        $seat        = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Cloud Seat', 'unit' => 'Seat', 'sale_price' => '10.00']);

        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();

        $this->plan = $this->postJson('/api/v1/subscriptions/plans', [
            'code' => 'GOLD', 'name' => 'Gold', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active',
            'lines' => [
                ['item_id' => $support->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '50'],
                ['item_id' => $seat->id, 'billing_model' => 'per_unit', 'quantity' => '5', 'unit_price' => '10'],
            ],
        ])->assertCreated()->json('data');

        $this->onDay('2027-01-01');
    }

    private function onDay(string $day): void
    {
        $this->travelTo(CarbonImmutable::parse("{$day} 10:00", app(BusinessCalendar::class)->timezone($this->business)));
    }

    /** The hourly run on $day, as the scheduler runs it - no one signed in. */
    private function runOn(string $day): void
    {
        $this->onDay($day);
        $this->app['auth']->forgetGuards();
        $this->artisan('customer-subscriptions:invoice')->assertSuccessful();
        Sanctum::actingAs($this->user);
    }

    /** $contact on Gold at Dhaka from 1 January, issued automatically, its first period invoiced: $100.00, due on 8 January. */
    private function invoiced(?Contact $contact = null): array
    {
        $subscription = $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => ($contact ?? $this->karim)->id, 'customer_plan_id' => $this->plan['id'], 'plan_version' => 1, 'location_id' => $this->dhaka->id,
            'start_date' => '2027-01-01', 'anchor_date' => '2027-01-01', 'lines' => [['quantity' => null], ['quantity' => '5']], 'addons' => [],
            'invoice_method' => 'issue', 'status' => 'active', 'agreed' => true,
        ])->assertCreated()->json('data');
        $this->runOn('2027-01-01');

        return $subscription;
    }

    /** Its $number-th billing period's invoice. */
    private function invoiceOf(array $subscription, int $number = 1): SalesDocument
    {
        return $this->periodOf($subscription, $number)->invoice;
    }

    private function periodOf(array $subscription, int $number): CustomerSubscriptionPeriod
    {
        return CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $subscription['id'])->where('kind', 'period')->where('sequence', $number - 1)->sole();
    }

    private function stored(array $subscription): CustomerSubscription
    {
        return CustomerSubscription::query()->findOrFail($subscription['id']);
    }

    private function shown(array $subscription): array
    {
        return $this->getJson(self::SUBSCRIPTIONS."/{$subscription['id']}")->assertOk()->json('data');
    }

    private function events(array $subscription): array
    {
        return CustomerSubscriptionEvent::query()->where('customer_subscription_id', $subscription['id'])->orderBy('id')->pluck('event')->all();
    }

    /** Its history's latest $event: what it says, and by whom. */
    private function entry(array $subscription, string $event): array
    {
        return (fn (array $entry) => [$entry['from_status'], $entry['to_status'], $entry['effective_on'], $entry['note'], $entry['by']])(collect($this->shown($subscription)['history'])->firstWhere('event', $event));
    }

    private function listed(string $status): array
    {
        return $this->getJson(self::SUBSCRIPTIONS."?status={$status}")->assertOk()->json('data.*.id');
    }

    private function settings(array $fields): TestResponse
    {
        return $this->putJson(self::SETTINGS, ['subscription_prefix' => 'SUB-', 'default_interval_count' => 1, 'default_interval_unit' => 'month', 'default_timing' => 'advance', ...$fields]);
    }

    private function pay(SalesDocument $invoice, string $amount): void
    {
        $cash = $this->business->paymentAccounts()->firstOrCreate(['type' => 'cash', 'name' => 'Cash'], ['currency' => 'USD'])->id;

        $this->postJson("/api/v1/sales/invoices/{$invoice->id}/payments", ['payment_date' => CarbonImmutable::now()->toDateString(), 'payment_account_id' => $cash, 'amount' => $amount])->assertCreated();
    }

    private function logged(string $description, bool $bySomeone = false): void
    {
        $this->assertTrue(ActivityLog::query()->where('description', $description)->when($bySomeone, fn ($query) => $query->where('user_id', $this->user->id), fn ($query) => $query->whereNull('user_id'))->exists(), "Not logged: {$description}");
    }

    public function test_past_due_so_many_days_it_is_suspended_and_reinstated_once_its_invoices_are_paid(): void
    {
        $this->settings(['suspend_after_days' => 30])->assertOk();
        $subscription = $this->invoiced();
        $january      = $this->invoiceOf($subscription);

        // February invoiced - Past Due since 9 January - then a change made for its next renewal, 1 March.
        $this->runOn('2027-02-01');
        $february = $this->invoiceOf($subscription, 2);
        $this->postJson(self::SUBSCRIPTIONS."/{$subscription['id']}/changes", ['lines' => [['plan_position' => 1, 'quantity' => '6']], 'effective' => 'renewal'])->assertOk();
        $this->assertSame(['past_due', '2027-01-09', 'scheduled'], [$this->stored($subscription)->dunning, $this->stored($subscription)->past_due_on->toDateString(), CustomerSubscriptionChange::query()->sole()->status]);

        // 29 days overdue: not yet. 30: suspended - paused by the schedule, its billing stopped and its access suspended, until its invoices are paid.
        $this->runOn('2027-02-06');
        $this->assertSame(['active', 'past_due'], [$this->stored($subscription)->status, $this->stored($subscription)->dunning]);
        $this->runOn('2027-02-07');
        $this->runOn('2027-02-07');
        $why   = "Past due 30 days: invoice {$january->number}, due on 08 Jan 2027, is unpaid.";
        $shown = $this->shown($subscription);
        $this->assertSame(['paused', 'suspended'], [$shown['status'], $shown['dunning']]);
        $this->assertSame(['paused_on' => '2027-02-07', 'resumes_on' => null, 'reason' => $why, 'billing' => 'stop', 'access' => 'suspend', 'paused_by' => null], array_intersect_key($shown['pause'], array_flip(['paused_on', 'resumes_on', 'reason', 'billing', 'access', 'paused_by'])));
        $this->assertSame(['activated', 'past_due', 'suspended'], $this->events($subscription));
        $this->assertSame(['active', 'paused', '2027-02-07', "{$why} Its change 1, waiting for 01 Mar 2027, cancelled.", null], $this->entry($subscription, 'suspended'));
        $this->assertSame([CustomerSubscriptionChange::CANCELLED, null], [CustomerSubscriptionChange::query()->sole()->status, CustomerSubscriptionChange::query()->sole()->cancelled_by]);
        $this->logged("Suspended subscription SUB-00001 - its change 1, waiting for 01 Mar 2027, cancelled: {$why}");
        Mail::assertQueued(RecordMail::class, 1);
        Mail::assertQueued(RecordMail::class, fn (RecordMail $mail) => $mail->hasTo('karim@example.test')
            && $mail->mailSubject === 'Your subscription SUB-00001 is suspended'
            && str_contains($mail->body, "Your subscription SUB-00001 to Gold is suspended from 07 Feb 2027: invoice {$january->number}, due on 08 Jan 2027, is unpaid - USD 100.00. It is reinstated once your overdue invoices are paid."));
        $this->logged('E-mailed Karim Rahman that subscription SUB-00001 is suspended');

        // Listed as Suspended, not Paused, nor Past Due.
        $this->assertSame([$subscription['id']], $this->listed('suspended'));
        $this->assertSame([], $this->listed('paused'));
        $this->assertSame([], $this->listed('past_due'));

        // Not resumed by hand, nor on a day.
        $refused = 'SUB-00001 is suspended for its overdue invoices: it is reinstated once they are paid.';
        $this->deleteJson(self::SUBSCRIPTIONS."/{$subscription['id']}/pause")->assertStatus(409)->assertJsonPath('message', $refused);
        $this->patchJson(self::SUBSCRIPTIONS."/{$subscription['id']}/pause", ['resumes_on' => '2027-03-10'])->assertStatus(409)->assertJsonPath('message', $refused);

        // March begins while it is suspended: not billed.
        $this->runOn('2027-03-01');
        $this->assertSame(['paused', null], [$this->periodOf($subscription, 3)->status, $this->periodOf($subscription, 3)->sales_document_id]);

        // January paid: February is overdue still. February paid too: reinstated at once, by whoever recorded it - billed from April.
        $this->onDay('2027-03-03');
        $this->pay($january, '100');
        $this->assertSame(['paused', 'suspended'], [$this->stored($subscription)->status, $this->stored($subscription)->dunning]);
        $this->pay($february, '100');
        $shown = $this->shown($subscription);
        $this->assertSame(['active', null, null, null, '2027-04-01'], [$shown['status'], $shown['dunning'], $shown['past_due_on'], $shown['pause'], $shown['schedule']['next_invoice_date']]);
        $this->assertSame(['paused', 'active', '2027-03-03', 'None of its invoices is overdue now. Not billed while it was suspended: 1 billing period.'], array_slice($this->entry($subscription, 'reinstated'), 0, 4));
        $this->assertSame($this->user->id, CustomerSubscriptionEvent::query()->where('event', 'reinstated')->sole()->user_id);
        $this->logged('Subscription SUB-00001 reinstated: none of its invoices is overdue - 1 billing period not billed while it was suspended', true);
        $pause = CustomerSubscriptionPause::query()->sole();
        $this->assertSame(['2027-03-03', $this->user->id], [$pause->resumed_on->toDateString(), $pause->resumed_by]);
        $this->assertSame([$subscription['id']], $this->listed('active'));

        $this->runOn('2027-04-01');
        $this->assertSame('invoiced', $this->periodOf($subscription, 4)->status);
        $this->assertSame(['activated', 'past_due', 'suspended', 'reinstated'], $this->events($subscription));
    }

    public function test_past_due_so_many_more_days_it_is_cancelled(): void
    {
        $this->settings(['suspend_after_days' => 30, 'cancel_after_days' => 45])->assertOk();
        $subscription = $this->invoiced();
        $january      = $this->invoiceOf($subscription);

        $this->runOn('2027-02-07');
        $this->assertSame('suspended', $this->stored($subscription)->dunning);

        // 45 days overdue: cancelled at once, at the business's request - nothing credited, what is overdue still due.
        $this->runOn('2027-02-21');
        $this->assertSame('paused', $this->stored($subscription)->status);
        $this->runOn('2027-02-22');
        $this->runOn('2027-02-22');
        $why    = "Past due 45 days: invoice {$january->number}, due on 08 Jan 2027, is unpaid.";
        $stored = $this->stored($subscription);
        $this->assertSame(['cancelled', '2027-02-22', 'now', 'business', $why, false, null, null, null, 'suspended'], [
            $stored->status, $stored->cancels_on->toDateString(), $stored->cancel_when, $stored->cancel_requested_by, $stored->cancel_reason, $stored->cancel_credit,
            $stored->ended_by, $stored->cancel_scheduled_by, $stored->next_invoice_date, $stored->dunning,
        ]);
        $this->assertSame(['activated', 'past_due', 'suspended', 'cancelled'], $this->events($subscription));
        $this->assertSame(['paused', 'cancelled', '2027-02-22', $why, null], $this->entry($subscription, 'cancelled'));
        $this->logged("Cancelled subscription SUB-00001: {$why}");
        Mail::assertQueued(RecordMail::class, 2);
        Mail::assertQueued(RecordMail::class, fn (RecordMail $mail) => $mail->mailSubject === 'Your subscription SUB-00001 is cancelled'
            && str_contains($mail->body, "Your subscription SUB-00001 to Gold is cancelled from 22 Feb 2027: invoice {$january->number}, due on 08 Jan 2027, is unpaid - USD 100.00. What is overdue is still due."));
        $this->logged('E-mailed Karim Rahman that subscription SUB-00001 is cancelled');
        $this->assertSame(SalesDocument::query()->count(), SalesDocument::query()->where('type', 'invoice')->count());
    }

    public function test_never_suspended_it_is_cancelled_while_past_due_and_one_paused_by_hand_is_cancelled_not_suspended(): void
    {
        $this->settings(['suspend_after_days' => null, 'cancel_after_days' => 10])->assertOk();
        $subscription = $this->invoiced();

        $this->runOn('2027-01-17');
        $this->assertSame(['active', 'past_due'], [$this->stored($subscription)->status, $this->stored($subscription)->dunning]);
        $this->runOn('2027-01-18');
        $this->assertSame('cancelled', $this->stored($subscription)->status);
        $this->assertSame(['activated', 'past_due', 'cancelled'], $this->events($subscription));
        $this->assertSame('active', $this->entry($subscription, 'cancelled')[0]);

        // Paused by hand while Past Due: never suspended - it is paused - but cancelled all the same.
        $this->settings(['suspend_after_days' => 5, 'cancel_after_days' => 40])->assertOk();
        $nadia  = $this->business->contacts()->create(['name' => 'Nadia Islam', 'role' => 'customer', 'email' => 'nadia@example.test', 'customer_payment_terms' => 7]);
        $second = $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => $nadia->id, 'customer_plan_id' => $this->plan['id'], 'plan_version' => 1, 'location_id' => $this->dhaka->id,
            'start_date' => '2027-01-18', 'anchor_date' => '2027-01-18', 'lines' => [['quantity' => null], ['quantity' => '5']], 'addons' => [],
            'invoice_method' => 'issue', 'status' => 'active', 'agreed' => true,
        ])->assertCreated()->json('data');
        $this->runOn('2027-01-18');
        $this->runOn('2027-01-26');
        $this->postJson(self::SUBSCRIPTIONS."/{$second['id']}/pause", ['reason' => 'Customer travelling', 'billing' => 'stop', 'access' => 'keep', 'resumes_on' => null])->assertOk();
        $this->runOn('2027-02-05');
        $this->assertSame(['paused', 'past_due', 'Customer travelling'], [$this->stored($second)->status, $this->stored($second)->dunning, CustomerSubscriptionPause::query()->sole()->reason]);
        $this->runOn('2027-03-06');
        $this->assertSame(['cancelled', 'past_due'], [$this->stored($second)->status, $this->stored($second)->dunning]);
        $this->assertSame(['activated', 'past_due', 'paused', 'cancelled'], $this->events($second));
    }

    public function test_the_rules_are_the_business_s_and_never_at_first(): void
    {
        $this->getJson(self::SETTINGS)->assertOk()->assertJsonPath('data.suspend_after_days', null)->assertJsonPath('data.cancel_after_days', null);

        $never = 'Enter whole days, from 1 to 365 - or leave it empty: never.';
        $this->settings(['suspend_after_days' => 0])->assertUnprocessable()->assertJsonValidationErrors(['suspend_after_days' => $never]);
        $this->settings(['cancel_after_days' => 366])->assertUnprocessable()->assertJsonValidationErrors(['cancel_after_days' => $never]);
        $this->settings(['suspend_after_days' => 30, 'cancel_after_days' => 30])->assertUnprocessable()
            ->assertJsonValidationErrors(['cancel_after_days' => 'Cancel after more days than it is suspended after - or never suspend it.']);
        $this->settings(['suspend_after_days' => 30, 'cancel_after_days' => 60])->assertOk()
            ->assertJsonPath('data.suspend_after_days', 30)->assertJsonPath('data.cancel_after_days', 60);
        $this->assertSame([['setting' => 'suspend_after_days', 'from' => null, 'to' => '30'], ['setting' => 'cancel_after_days', 'from' => null, 'to' => '60']], collect(ActivityLog::query()->where('description', 'Updated the Customer Subscriptions settings')->latest('id')->first()->properties['changes'])->whereIn('setting', ['suspend_after_days', 'cancel_after_days'])->values()->all());

        // Saved as they read: one left out keeps its value.
        $this->putJson(self::SETTINGS, ['subscription_prefix' => 'SUB-', 'default_interval_count' => 1, 'default_interval_unit' => 'month', 'default_timing' => 'advance', 'cancel_after_days' => 20])->assertUnprocessable()
            ->assertJsonValidationErrors(['cancel_after_days' => 'Cancel after more days than it is suspended after - or never suspend it.']);
        $this->settings(['suspend_after_days' => null, 'cancel_after_days' => 20])->assertOk()->assertJsonPath('data.suspend_after_days', null);

        // Never, as at first: Past Due as long as it is, not suspended.
        $this->settings(['suspend_after_days' => null, 'cancel_after_days' => null])->assertOk();
        $subscription = $this->invoiced();
        $this->runOn('2027-04-01');
        $this->assertSame(['active', 'past_due'], [$this->stored($subscription)->status, $this->stored($subscription)->dunning]);
        Mail::assertNothingQueued();
    }

    public function test_a_customer_without_an_e_mail_address_is_suspended_all_the_same(): void
    {
        $this->settings(['suspend_after_days' => 30])->assertOk();
        $nadia        = $this->business->contacts()->create(['name' => 'Nadia Islam', 'role' => 'customer', 'customer_payment_terms' => 7]);
        $subscription = $this->invoiced($nadia);

        $this->runOn('2027-02-07');
        $this->assertSame(['paused', 'suspended'], [$this->stored($subscription)->status, $this->stored($subscription)->dunning]);
        Mail::assertNothingQueued();
        $this->logged('Could not tell Nadia Islam that subscription SUB-00001 is suspended: they have no e-mail address');
    }
}
