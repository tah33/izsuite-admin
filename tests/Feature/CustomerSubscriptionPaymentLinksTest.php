<?php

namespace Tests\Feature;

use App\Jobs\SendDocumentEmail;
use App\Mail\RecordMail;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\CustomerSubscriptionEvent;
use App\Models\User\CustomerSubscriptionPaymentReport;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\DocumentLink;
use App\Models\User\Location;
use App\Models\User\PaymentAccount;
use App\Models\User\SalesDocument;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use App\Services\Shared\BusinessCalendar;
use App\Support\Permissions;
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
 * Doc 20 Phase G3a: a subscription invoice's payment link (20.25) - its
 * secure link's page showing what is due and how to pay it, and taking the
 * customer's word that they paid - and the business recording that payment,
 * or marking it not received: a failed payment (20.26).
 */
class CustomerSubscriptionPaymentLinksTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const SUBSCRIPTIONS = '/api/v1/subscriptions/subscriptions';

    private const REPORTS = '/api/v1/subscriptions/payment-reports';

    private User $user;

    private Workspace $business;

    private Location $dhaka;

    private Contact $karim;

    private PaymentAccount $bank;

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
        $this->bank  = $this->business->paymentAccounts()->create(['type' => 'bank', 'name' => 'City Bank', 'currency' => 'USD', 'bank_name' => 'City Bank PLC', 'holder_name' => 'Billing Starter', 'account_number' => '1234567890', 'show_on_documents' => true]);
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

    private function periodOf(array $subscription): CustomerSubscriptionPeriod
    {
        return CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $subscription['id'])->where('kind', 'period')->where('sequence', 0)->sole();
    }

    /** Send Payment Link on its first invoice: the address its page is at. */
    private function linkOf(array $subscription): string
    {
        $this->postJson("/api/v1/subscriptions/recurring-invoices/{$this->periodOf($subscription)->id}/payment-link")->assertOk();

        return '/d/'.DocumentLink::query()->sole()->token;
    }

    /** The customer telling of a payment on the page at $page. */
    private function report(string $page, array $fields = []): TestResponse
    {
        return $this->post("{$page}/payment", ['amount' => '100.00', 'paid_on' => CarbonImmutable::now()->toDateString(), 'payment_account_id' => $this->bank->id, 'reference' => 'TRX-1', 'name' => 'Karim', ...$fields]);
    }

    private function waiting(): CustomerSubscriptionPaymentReport
    {
        return CustomerSubscriptionPaymentReport::query()->where('status', 'reported')->sole();
    }

    private function logged(string $description, ?bool $bySomeone = true): void
    {
        $this->assertTrue(ActivityLog::query()->where('description', $description)->when($bySomeone, fn ($query) => $query->where('user_id', $this->user->id), fn ($query) => $query->whereNull('user_id'))->exists(), "Not logged: {$description}");
    }

    public function test_its_link_shows_what_is_due_and_how_to_pay_and_takes_the_customers_word_that_they_paid(): void
    {
        $subscription = $this->invoiced();
        $invoice      = $this->periodOf($subscription)->invoice;

        // Send Payment Link: its link e-mailed to its customer.
        $this->postJson("/api/v1/subscriptions/recurring-invoices/{$this->periodOf($subscription)->id}/payment-link")->assertOk()
            ->assertJsonPath('message', 'Payment link e-mailed to karim@example.test.');
        $page = '/d/'.DocumentLink::query()->sole()->token;
        Mail::assertQueued(RecordMail::class, fn (RecordMail $mail) => $mail->hasTo('karim@example.test') && $mail->mailSubject === "Invoice {$invoice->number}: USD 100.00 to pay"
            && str_contains($mail->body, "Invoice {$invoice->number} for your subscription SUB-00001 to Gold has USD 100.00 to pay, due on 08 Jan 2027.") && str_contains($mail->body, $page));
        $this->logged("E-mailed Karim Rahman a payment link for invoice {$invoice->number}");

        // Its page, on Sales Lite: what is due, and how to pay it.
        $this->get($page)->assertOk()
            ->assertSee('Pay This Invoice')->assertSee("Invoice {$invoice->number}, due on 08 Jan 2027.")->assertSee('USD 100.00 to pay')
            ->assertSee('City Bank PLC')->assertSee('1234567890')->assertSee("Tell Us You've Paid", false);

        // More than it owes, a day to come, or an account it does not show: refused, on its payment form.
        $cash = $this->business->paymentAccounts()->create(['type' => 'cash', 'name' => 'Cash', 'currency' => 'USD']);
        $this->report($page, ['amount' => '150.00'])->assertSessionHasErrors(['amount' => "Invoice {$invoice->number} has USD 100.00 to pay: tell us of that much at most."], null, 'payment');
        $this->report($page, ['paid_on' => '2027-01-02'])->assertSessionHasErrors(['paid_on' => 'Give the day you paid: today at the latest.'], null, 'payment');
        $this->report($page, ['payment_account_id' => $cash->id])->assertSessionHasErrors(['payment_account_id' => 'Choose one of the accounts shown - or Another Way.'], null, 'payment');
        $this->report($page, ['amount' => ''])->assertSessionHasErrors(['amount' => 'Enter the amount you paid.'], null, 'payment');
        $this->assertSame(0, CustomerSubscriptionPaymentReport::query()->count());

        // Told: kept, waiting, as the customer's doing - the page then says so, and takes no other.
        $this->report($page)->assertRedirect("{$page}#pay")->assertSessionHas('reported', 'Thank you: we will confirm your payment once it reaches us.');
        $report = $this->waiting();
        $this->assertSame([$this->bank->id, 'City Bank', '100.00', '2027-01-01', 'TRX-1', 'Karim'], [$report->payment_account_id, $report->account_name, $report->amount, $report->paid_on->toDateString(), $report->reference, $report->name]);
        $this->logged("Karim Rahman reported paying invoice {$invoice->number} through its link: USD 100.00 on 01 Jan 2027, into City Bank, reference TRX-1 (as Karim)", false);
        $this->get($page)->assertOk()->assertSee('You told us you paid USD 100.00 on 01 Jan 2027, into City Bank, reference TRX-1: we will confirm it once it reaches us.')->assertDontSee("Tell Us You've Paid", false);
        $this->report($page)->assertSessionHasErrors(['amount' => 'We have your payment already: we will confirm it once it reaches us.'], null, 'payment');

        // The business sees it on the invoice's row - and Recurring Invoices' Payment Reported lists it.
        $this->getJson(self::SUBSCRIPTIONS."/{$subscription['id']}/invoices")->assertOk()
            ->assertJsonPath('data.0.invoice.report.id', $report->id)
            ->assertJsonPath('data.0.invoice.report.amount', '100.00')
            ->assertJsonPath('data.0.invoice.report.account', 'City Bank')
            ->assertJsonPath('data.0.invoice.report.payment_account_id', $this->bank->id)
            ->assertJsonPath('data.0.invoice.report.reference', 'TRX-1');
        $this->assertSame([$this->periodOf($subscription)->id], $this->getJson('/api/v1/subscriptions/recurring-invoices?status=reported')->assertOk()->json('data.*.id'));

    }

    public function test_a_reported_payment_is_recorded_as_it_reached_the_business(): void
    {
        $subscription = $this->invoiced();
        $invoice      = $this->periodOf($subscription)->invoice;
        $page         = $this->linkOf($subscription);
        $this->report($page, ['payment_account_id' => '', 'reference' => null])->assertSessionHasNoErrors();
        $report = $this->waiting();
        $this->assertSame([null, null, 'another way'], [$report->payment_account_id, $report->account_name, $report->into()]);

        // 60.00 of it reached City Bank: recorded through Sales, the report with it - 40.00 still to pay, and the page asks for it again.
        $this->postJson(self::REPORTS."/{$report->id}/record", ['payment_date' => '2027-01-01', 'payment_account_id' => $this->bank->id, 'amount' => '60.00', 'method' => 'bank_transfer', 'reference' => 'TRX-1'])->assertOk()
            ->assertJsonPath('message', 'Payment recorded. Receipt RCT-00001.')
            ->assertJsonPath('data.id', $report->id)
            // The payment it became, for the files kept with that.
            ->assertJsonPath('data.payment_id', fn (int $payment) => $payment === $report->refresh()->sales_payment_id);
        $report->refresh();
        $this->assertSame(['recorded', $this->user->id], [$report->status, $report->handled_by]);
        $this->assertSame(['40.00', 'RCT-00001'], [SalesDocument::query()->findOrFail($invoice->id)->balance_due, $report->payment->number]);
        $this->logged("Recorded payment RCT-00001 for invoice {$invoice->number} as Karim Rahman reported it through its link");
        $this->postJson(self::REPORTS."/{$report->id}/record", ['payment_date' => '2027-01-01', 'payment_account_id' => $this->bank->id, 'amount' => '40.00'])->assertStatus(409)
            ->assertJsonPath('message', "The payment reported for invoice {$invoice->number} is recorded already.");
        $this->get($page)->assertOk()->assertSee('USD 40.00 to pay')->assertSee("Tell Us You've Paid", false);
        $this->assertSame([], $this->getJson('/api/v1/subscriptions/recurring-invoices?status=reported')->assertOk()->json('data'));

        // The rest reported and recorded: paid - nothing to pay, no form.
        $this->report($page, ['amount' => '40.00'])->assertSessionHasNoErrors();
        $this->postJson(self::REPORTS."/{$this->waiting()->id}/record", ['payment_date' => '2027-01-01', 'payment_account_id' => $this->bank->id, 'amount' => '40.00'])->assertOk();
        $this->assertSame('0.00', SalesDocument::query()->findOrFail($invoice->id)->balance_due);
        $this->get($page)->assertOk()->assertDontSee('Pay This Invoice');
        $this->report($page)->assertSessionHasErrors(['amount' => "Invoice {$invoice->number} has nothing left to pay."], null, 'payment');
    }

    public function test_a_reported_payment_not_received_is_a_failed_payment_and_dunning_goes_on(): void
    {
        $subscription = $this->invoiced();
        $invoice      = $this->periodOf($subscription)->invoice;
        $page         = $this->linkOf($subscription);

        // Past due from 9 January; on the 10th Karim says they paid.
        $this->runOn('2027-01-09');
        $this->onDay('2027-01-10');
        $this->report($page)->assertSessionHasNoErrors();
        $report = $this->waiting();

        $this->postJson(self::REPORTS."/{$report->id}/not-received", ['reason' => ''])->assertUnprocessable()->assertJsonValidationErrors(['reason' => 'Say why, for the customer: they are e-mailed it.']);

        $why = 'Nothing with reference TRX-1 reached City Bank.';
        $this->postJson(self::REPORTS."/{$report->id}/not-received", ['reason' => $why])->assertOk()
            ->assertJsonPath('message', 'Marked not received. Karim Rahman is e-mailed why, with the link to pay.')
            ->assertJsonPath('data.id', $report->id);
        $this->assertSame(['not_received', $why, $this->user->id], [$report->refresh()->status, $report->reason, $report->handled_by]);

        // A failed payment: in its history - its status as it was - and its customer told why, with the link.
        $entry = collect($this->getJson(self::SUBSCRIPTIONS."/{$subscription['id']}")->assertOk()->json('data.history'))->firstWhere('event', CustomerSubscriptionEvent::PAYMENT_FAILED);
        $this->assertSame(['active', 'active', '2027-01-10', "Karim Rahman reported paying invoice {$invoice->number} on 10 Jan 2027 - USD 100.00 on 10 Jan 2027, into City Bank, reference TRX-1 - but it did not reach us: {$why}"],
            [$entry['from_status'], $entry['to_status'], $entry['effective_on'], $entry['note']]);
        Mail::assertQueued(RecordMail::class, fn (RecordMail $mail) => $mail->mailSubject === "Your payment for invoice {$invoice->number} has not reached us"
            && str_contains($mail->body, "The payment of USD 100.00 you told us you made on 10 Jan 2027 for invoice {$invoice->number}, into City Bank, reference TRX-1, has not reached us: {$why}")
            && str_contains($mail->body, "Invoice {$invoice->number} has USD 100.00 still to pay.") && str_contains($mail->body, $page));
        $this->logged("Marked the payment Karim Rahman reported for invoice {$invoice->number} as not received: {$why}");
        $this->logged("E-mailed Karim Rahman that their payment for invoice {$invoice->number} has not reached us");

        // Still owing, so still Past Due; marked again, refused - and the customer may tell of another.
        $this->assertSame('past_due', $this->getJson(self::SUBSCRIPTIONS."/{$subscription['id']}")->json('data.dunning'));
        $this->postJson(self::REPORTS."/{$report->id}/not-received", ['reason' => $why])->assertStatus(409)
            ->assertJsonPath('message', "The payment reported for invoice {$invoice->number} is marked not received already.");
        $this->get($page)->assertOk()->assertSee("Tell Us You've Paid", false);
        $this->report($page, ['reference' => 'TRX-2'])->assertSessionHasNoErrors();
        $this->assertSame('TRX-2', $this->waiting()->reference);
    }

    public function test_who_may_send_its_link_and_answer_a_report(): void
    {
        $rahim        = $this->business->contacts()->create(['name' => 'Rahim Uddin', 'role' => 'customer', 'customer_payment_terms' => 7]);
        $subscription = $this->invoiced();
        $other        = $this->invoiced($rahim);

        // No e-mail address: nothing sent.
        $this->postJson("/api/v1/subscriptions/recurring-invoices/{$this->periodOf($other)->id}/payment-link")->assertStatus(409)
            ->assertJsonPath('message', 'Rahim Uddin has no e-mail address: add one to their contact first.');

        $page = $this->linkOf($subscription);
        $this->report($page)->assertSessionHasNoErrors();
        $report = $this->waiting();

        // One who may view subscriptions, but not send invoices nor record payments: neither.
        $viewer = User::factory()->create();
        $role   = $this->business->roles()->create(['name' => 'Viewer', 'permissions' => Permissions::expand(['subscriptions.subscriptions.view', 'sales.values.view'])]);
        $this->business->members()->create(['user_id' => $viewer->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);
        Sanctum::actingAs($viewer);
        $this->postJson("/api/v1/subscriptions/recurring-invoices/{$this->periodOf($subscription)->id}/payment-link")->assertForbidden();
        $this->postJson(self::REPORTS."/{$report->id}/record", ['payment_date' => '2027-01-01', 'payment_account_id' => $this->bank->id, 'amount' => '100.00'])->assertForbidden();
        $this->postJson(self::REPORTS."/{$report->id}/not-received", ['reason' => 'No.'])->assertForbidden();

        // It sees the report on the row all the same; one who may not see Sales values, not.
        $this->getJson(self::SUBSCRIPTIONS."/{$subscription['id']}/invoices")->assertOk()->assertJsonPath('data.0.invoice.report.id', $report->id);
        $blind = User::factory()->create();
        $this->business->members()->create(['user_id' => $blind->id, 'status' => 'active', 'location_access' => WorkspaceMember::ALL_LOCATIONS,
            'role_id' => $this->business->roles()->create(['name' => 'Subscriptions only', 'permissions' => Permissions::expand(['subscriptions.subscriptions.view'])])->id]);
        Sanctum::actingAs($blind);
        $this->getJson(self::SUBSCRIPTIONS."/{$subscription['id']}/invoices")->assertOk()->assertJsonPath('data.0.invoice.report', null);
        $this->assertSame('reported', $report->refresh()->status);
    }
}
