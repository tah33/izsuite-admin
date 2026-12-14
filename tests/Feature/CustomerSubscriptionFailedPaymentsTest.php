<?php

namespace Tests\Feature;

use App\Jobs\SendDocumentEmail;
use App\Mail\RecordMail;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionEvent;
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
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 20 Phase G3b: a payment on a subscription's invoice reversed in Sales
 * because it failed (20.26) - in its subscription's history, its customer
 * e-mailed why with the link to pay, dunning going on - while one reversed
 * as a mistake, or on another invoice, is reversed as before.
 */
class CustomerSubscriptionFailedPaymentsTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const SUBSCRIPTIONS = '/api/v1/subscriptions/subscriptions';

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
        $this->bank  = $this->business->paymentAccounts()->create(['type' => 'bank', 'name' => 'City Bank', 'currency' => 'USD', 'bank_name' => 'City Bank PLC', 'account_number' => '1234567890', 'show_on_documents' => true]);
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

    private function invoiceOf(array $subscription): SalesDocument
    {
        return CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $subscription['id'])->where('kind', 'period')->where('sequence', 0)->sole()->invoice;
    }

    /** $amount paid on invoice $id into City Bank by cheque, today: its payment's id. */
    private function paid(int $id, string $amount = '100.00'): int
    {
        return $this->postJson("/api/v1/sales/invoices/{$id}/payments", [
            'payment_date' => CarbonImmutable::now()->toDateString(), 'payment_account_id' => $this->bank->id, 'amount' => $amount, 'method' => 'cheque', 'reference' => 'CHQ-1',
        ])->assertCreated()->json('data.id');
    }

    /** @return Collection<int, CustomerSubscriptionEvent> */
    private function failures(array $subscription): Collection
    {
        return CustomerSubscriptionEvent::query()->where('customer_subscription_id', $subscription['id'])->where('event', CustomerSubscriptionEvent::PAYMENT_FAILED)->get();
    }

    private function logged(string $description): void
    {
        $this->assertTrue(ActivityLog::query()->where('description', $description)->where('user_id', $this->user->id)->exists(), "Not logged: {$description}");
    }

    public function test_a_payment_on_its_invoice_reversed_as_failed_is_a_failed_payment_and_dunning_goes_on(): void
    {
        $subscription = $this->invoiced();
        $invoice      = $this->invoiceOf($subscription);
        $this->onDay('2027-01-05');
        $payment = $this->paid($invoice->id);

        // Its receipt may be reversed as failed.
        $this->getJson("/api/v1/sales/payments/{$payment}")->assertOk()->assertJsonPath('data.actions', ['reverse', 'fail']);

        // Failed, why is needed: its customer is e-mailed it.
        $this->postJson("/api/v1/sales/payments/{$payment}/reverse", ['failed' => true, 'reason' => ''])->assertUnprocessable()
            ->assertJsonValidationErrors(['reason' => 'Say why, for the customer: they are e-mailed it.']);

        // On 10 January its cheque bounced: reversed as failed - the invoice, due on the 8th, owes it again.
        $this->onDay('2027-01-10');
        $this->postJson("/api/v1/sales/payments/{$payment}/reverse", ['failed' => true, 'reason' => 'The cheque bounced.'])->assertOk()
            ->assertJsonPath('message', 'Payment RCT-00001 reversed as failed. Karim Rahman is e-mailed why, with the link to pay.')
            ->assertJsonPath('data.status', 'reversed')
            ->assertJsonPath('data.reversal_reason', 'The cheque bounced.')
            ->assertJsonPath('data.actions', []);
        $this->getJson("/api/v1/sales/invoices/{$invoice->id}")->assertJsonPath('data.balance_due', '100.00')->assertJsonPath('data.payment_status', 'unpaid');

        // In its history, its status as it was, by whoever reversed it.
        $failed = $this->failures($subscription)->sole();
        $this->assertSame(['active', 'active', '2027-01-10', $this->user->id], [$failed->from_status, $failed->to_status, $failed->effective_on->toDateString(), $failed->user_id]);
        $this->assertSame("Payment RCT-00001 for invoice {$invoice->number} - USD 100.00 on 05 Jan 2027, reference CHQ-1 - failed and was reversed: The cheque bounced.", $failed->note);
        $this->getJson(self::SUBSCRIPTIONS."/{$subscription['id']}")->assertOk()->assertJsonPath('data.history.0.event', 'payment_failed');

        // Its customer told why, with the link to pay - and the link's page asks for it again.
        $page = '/d/'.DocumentLink::query()->sole()->token;
        Mail::assertQueued(RecordMail::class, fn (RecordMail $mail) => $mail->hasTo('karim@example.test') && $mail->mailSubject === "Your payment for invoice {$invoice->number} has failed"
            && str_contains($mail->body, "Your payment for invoice {$invoice->number} - USD 100.00 on 05 Jan 2027, reference CHQ-1, receipt RCT-00001 - has failed: The cheque bounced.")
            && str_contains($mail->body, "Invoice {$invoice->number} has USD 100.00 to pay.") && str_contains($mail->body, $page));
        $this->logged('Reversed payment RCT-00001');
        $this->logged("Marked payment RCT-00001 for invoice {$invoice->number} as failed: The cheque bounced.");
        $this->logged("E-mailed Karim Rahman that their payment RCT-00001 for invoice {$invoice->number} has failed");
        $this->get($page)->assertOk()->assertSee('USD 100.00 to pay')->assertSee("Tell Us You've Paid", false);

        // Dunning goes on: overdue since the 8th, Past Due on the hourly run.
        $this->runOn('2027-01-10');
        $this->assertSame(CustomerSubscription::PAST_DUE, CustomerSubscription::query()->findOrFail($subscription['id'])->dunning);

        // Reversed once.
        $this->postJson("/api/v1/sales/payments/{$payment}/reverse", ['failed' => true, 'reason' => 'Again.'])->assertConflict()->assertJsonPath('message', 'This payment was reversed already.');
        $this->assertCount(1, $this->failures($subscription));
    }

    public function test_only_a_payment_on_a_subscriptions_invoice_fails_and_one_reversed_as_a_mistake_does_not(): void
    {
        $rahim        = $this->business->contacts()->create(['name' => 'Rahim Uddin', 'role' => 'customer', 'customer_payment_terms' => 7]);
        $subscription = $this->invoiced();
        $other        = $this->invoiced($rahim);
        $this->onDay('2027-01-05');

        // A plain Sales invoice's payment: reversed, never as failed.
        $plain = $this->postJson('/api/v1/sales/invoices', ['contact_id' => $this->karim->id, 'location_id' => $this->dhaka->id, 'document_date' => '2027-01-05', 'currency' => 'USD', 'lines' => [['name' => 'Setup', 'quantity' => '1', 'unit_price' => '30.00']]])
            ->assertCreated()->json('data.id');
        $this->postJson("/api/v1/sales/invoices/{$plain}/issue")->assertOk();
        $payment = $this->paid($plain, '30.00');
        $this->getJson("/api/v1/sales/payments/{$payment}")->assertJsonPath('data.actions', ['reverse']);
        $this->postJson("/api/v1/sales/payments/{$payment}/reverse", ['failed' => true, 'reason' => 'Bounced.'])->assertConflict()
            ->assertJsonPath('message', "Only a payment on a subscription's invoice is reversed as failed.");
        $this->postJson("/api/v1/sales/payments/{$payment}/reverse", ['reason' => 'Recorded twice.'])->assertOk()->assertJsonPath('message', 'Payment RCT-00001 reversed.');

        // A subscription's, reversed as a mistake: nothing failed, no one told.
        $payment = $this->paid($this->invoiceOf($subscription)->id);
        $this->postJson("/api/v1/sales/payments/{$payment}/reverse", ['reason' => 'Recorded on the wrong invoice.'])->assertOk()->assertJsonPath('message', 'Payment RCT-00002 reversed.');
        $this->assertCount(0, $this->failures($subscription));
        Mail::assertNotQueued(RecordMail::class);

        // One who may record payments but not reverse them: neither.
        $payment = $this->paid($this->invoiceOf($other)->id);
        $clerk   = User::factory()->create();
        $this->business->members()->create(['user_id' => $clerk->id, 'status' => 'active', 'location_access' => WorkspaceMember::ALL_LOCATIONS,
            'role_id' => $this->business->roles()->create(['name' => 'Clerk', 'permissions' => Permissions::expand(['sales.payments.view', 'sales.payments.record'])])->id]);
        Sanctum::actingAs($clerk);
        $this->getJson("/api/v1/sales/payments/{$payment}")->assertOk()->assertJsonPath('data.actions', []);
        $this->postJson("/api/v1/sales/payments/{$payment}/reverse", ['failed' => true, 'reason' => 'Bounced.'])->assertForbidden();

        // A customer without an e-mail address: failed all the same, not told. Why, at its 500 characters, kept whole
        // with the payment; the history's note, at most its column's 500, cut.
        Sanctum::actingAs($this->user);
        $why = 'The transfer came back. '.str_repeat('x', 476);
        $this->postJson("/api/v1/sales/payments/{$payment}/reverse", ['failed' => true, 'reason' => $why])->assertOk()
            ->assertJsonPath('message', 'Payment RCT-00003 reversed as failed. Rahim Uddin could not be e-mailed: tell them yourself.')
            ->assertJsonPath('data.reversal_reason', $why);
        $note = $this->failures($other)->sole()->note;
        $this->assertSame(500, mb_strlen($note));
        $this->assertStringStartsWith('Payment RCT-00003 for invoice ', $note);
        $this->assertStringEndsWith('xxx…', $note);
        $this->logged("Could not tell Rahim Uddin that their payment RCT-00003 for invoice {$this->invoiceOf($other)->number} has failed: they have no e-mail address");
        $this->assertTrue(ActivityLog::query()->where('description', 'like', 'Marked payment RCT-00003 for invoice % as failed: The transfer came back. xxx%…')->exists());
        Mail::assertNotQueued(RecordMail::class);
    }
}
