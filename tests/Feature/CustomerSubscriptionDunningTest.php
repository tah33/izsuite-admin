<?php

namespace Tests\Feature;

use App\Jobs\SendDocumentEmail;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionEvent;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\DocumentEmail;
use App\Models\User\Location;
use App\Models\User\SalesDocument;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Services\Shared\BusinessCalendar;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 20 Phase G2a: dunning's first part (20.27) - an overdue invoice of a
 * running subscription reminded on Settings' days after its due day, once
 * each, as the business's Reminder e-mail sent by no one; an active
 * subscription with an invoice overdue Past Due - shown as its status, in its
 * history and the Activity Log - and no longer once it is paid.
 */
class CustomerSubscriptionDunningTest extends TestCase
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

        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();

        $this->plan = $this->postJson('/api/v1/subscriptions/plans', [
            'code' => 'GOLD', 'name' => 'Gold', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active',
            'lines' => [['item_id' => $support->id, 'billing_model' => 'fixed', 'quantity' => '2', 'unit_price' => '50']],
        ])->assertCreated()->json('data');
    }

    private function today(): CarbonImmutable
    {
        return app(BusinessCalendar::class)->today($this->business);
    }

    /** The hourly run, as the scheduler runs it - no one signed in. */
    private function runSchedule(): void
    {
        $this->app['auth']->forgetGuards();
        $this->artisan('customer-subscriptions:invoice')->assertSuccessful();
        Sanctum::actingAs($this->user);
    }

    /** $contact on Gold at Dhaka from today, issued automatically, its first period invoiced: $100.00, due in 7 days. */
    private function invoiced(?Contact $contact = null): array
    {
        $subscription = $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => ($contact ?? $this->karim)->id, 'customer_plan_id' => $this->plan['id'], 'plan_version' => 1, 'location_id' => $this->dhaka->id,
            'start_date' => $this->today()->toDateString(), 'lines' => [['quantity' => null]], 'invoice_method' => 'issue', 'status' => 'active', 'agreed' => true,
        ])->assertCreated()->json('data');
        $this->runSchedule();

        return $subscription;
    }

    private function invoiceOf(array $subscription): SalesDocument
    {
        return CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $subscription['id'])->where('sequence', 0)->sole()->invoice;
    }

    /** The hourly run on the day $days after $invoice's due day. */
    private function runOn(SalesDocument $invoice, int $days): void
    {
        $this->travelTo(CarbonImmutable::parse(substr((string) $invoice->due_date, 0, 10), app(BusinessCalendar::class)->timezone($this->business))->addDays($days)->setTime(10, 0));
        $this->runSchedule();
    }

    private function reminders(SalesDocument $invoice): int
    {
        return DocumentEmail::query()->where('emailable_id', $invoice->id)->where('kind', DocumentEmail::REMINDER)->whereNull('sent_by')->count();
    }

    private function events(array $subscription): array
    {
        return CustomerSubscriptionEvent::query()->where('customer_subscription_id', $subscription['id'])->orderBy('id')->pluck('event')->all();
    }

    private function listed(string $status): array
    {
        return $this->getJson(self::SUBSCRIPTIONS."?status={$status}")->assertOk()->json('data.*.id');
    }

    private function settings(array $fields): \Illuminate\Testing\TestResponse
    {
        return $this->putJson(self::SETTINGS, ['subscription_prefix' => 'SUB-', 'default_interval_count' => 1, 'default_interval_unit' => 'month', 'default_timing' => 'advance', ...$fields]);
    }

    public function test_an_overdue_invoice_is_reminded_on_its_days_and_its_subscription_is_past_due(): void
    {
        $subscription = $this->invoiced();
        $invoice      = $this->invoiceOf($subscription);
        $due          = substr((string) $invoice->due_date, 0, 10);

        // On its due day: not overdue yet.
        $this->runOn($invoice, 0);
        $this->assertSame(0, $this->reminders($invoice));
        $this->assertNull(CustomerSubscription::find($subscription['id'])->dunning);

        // The day after: reminded, and Past Due from that day - once, though the run comes again.
        $this->runOn($invoice, 1);
        $this->runOn($invoice, 1);
        $this->assertSame(1, $this->reminders($invoice));
        Queue::assertPushed(SendDocumentEmail::class, 1);
        $this->assertSame(['to' => 'karim@example.test', 'subject' => true], ['to' => DocumentEmail::query()->sole()->to, 'subject' => str_contains(DocumentEmail::query()->sole()->subject, $invoice->number)]);
        $this->getJson(self::SUBSCRIPTIONS."/{$subscription['id']}")->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.dunning', 'past_due')
            ->assertJsonPath('data.past_due_on', CarbonImmutable::parse($due)->addDay()->toDateString());
        $this->assertSame(['activated', 'past_due'], $this->events($subscription));
        $this->assertTrue(ActivityLog::query()->where('description', 'like', "Subscription SUB-00001 is past due: invoice {$invoice->number} was due on %")->whereNull('user_id')->exists());
        $this->assertTrue(ActivityLog::query()->where('description', "Sent a payment reminder for invoice {$invoice->number} to karim@example.test: 1 day overdue")->exists());

        // Listed as Past Due, not Active.
        $this->assertSame([$subscription['id']], $this->listed('past_due'));
        $this->assertSame([], $this->listed('active'));
        $this->getJson(self::SUBSCRIPTIONS)->assertOk()->assertJsonPath('data.0.dunning', 'past_due');

        // Its second reminder on the 7th day after, not before; its third on the 14th - missed, made up for 2 days later, once.
        $this->runOn($invoice, 6);
        $this->assertSame(1, $this->reminders($invoice));
        $this->runOn($invoice, 7);
        $this->assertSame(2, $this->reminders($invoice));
        $this->runOn($invoice, 16);
        $this->runOn($invoice, 18);
        $this->assertSame(3, $this->reminders($invoice));
        $this->assertSame(['activated', 'past_due'], $this->events($subscription));
    }

    public function test_paid_it_is_no_longer_past_due_at_once(): void
    {
        $subscription = $this->invoiced();
        $invoice      = $this->invoiceOf($subscription);
        $this->runOn($invoice, 2);
        $cash = $this->business->paymentAccounts()->create(['type' => 'cash', 'name' => 'Cash', 'currency' => 'USD'])->id;
        $pay  = fn (string $amount) => $this->postJson("/api/v1/sales/invoices/{$invoice->id}/payments", ['payment_date' => $this->today()->toDateString(), 'payment_account_id' => $cash, 'amount' => $amount])->assertCreated();

        // Part of it paid: still overdue.
        $pay('40');
        $this->assertSame('past_due', CustomerSubscription::find($subscription['id'])->dunning);

        // The rest: Active again as it is recorded, by whoever recorded it.
        $pay('60');
        $this->getJson(self::SUBSCRIPTIONS."/{$subscription['id']}")->assertOk()->assertJsonPath('data.dunning', null)->assertJsonPath('data.past_due_on', null);
        $this->assertSame(['activated', 'past_due', 'paid_up'], $this->events($subscription));
        $this->assertSame($this->user->id, CustomerSubscriptionEvent::query()->where('event', 'paid_up')->sole()->user_id);
        $this->assertTrue(ActivityLog::query()->where('description', 'Subscription SUB-00001 is no longer past due: none of its invoices is overdue')->where('user_id', $this->user->id)->exists());
        $this->assertSame([$subscription['id']], $this->listed('active'));

        // Paid, it is reminded no more.
        $this->runOn($invoice, 7);
        $this->assertSame(1, $this->reminders($invoice));
        $this->assertNull(CustomerSubscription::find($subscription['id'])->dunning);
    }

    public function test_the_reminder_days_are_the_business_s(): void
    {
        $this->getJson(self::SETTINGS)->assertOk()->assertJsonPath('data.reminder_days', [1, 7, 14]);

        $this->settings(['reminder_days' => [0]])->assertUnprocessable()->assertJsonValidationErrors(['reminder_days.0' => 'Enter whole days, from 1 to 365, such as 1, 7, 14.']);
        $this->settings(['reminder_days' => [3, 3]])->assertUnprocessable()->assertJsonValidationErrors(['reminder_days.0' => 'Enter each day once.']);
        $this->settings(['reminder_days' => [1, 2, 3, 4, 5, 6, 7]])->assertUnprocessable()->assertJsonValidationErrors(['reminder_days' => 'Enter up to 6 days.']);
        $this->settings(['reminder_days' => [10, 3]])->assertOk()->assertJsonPath('data.reminder_days', [3, 10]);

        // On its 3rd day only; none at all - though Past Due all the same - once they are none.
        $subscription = $this->invoiced();
        $invoice      = $this->invoiceOf($subscription);
        $this->runOn($invoice, 1);
        $this->assertSame(0, $this->reminders($invoice));
        $this->assertSame('past_due', CustomerSubscription::find($subscription['id'])->dunning);
        $this->runOn($invoice, 3);
        $this->assertSame(1, $this->reminders($invoice));

        $this->settings(['reminder_days' => []])->assertOk()->assertJsonPath('data.reminder_days', []);
        $this->runOn($invoice, 10);
        $this->assertSame(1, $this->reminders($invoice));

        // Set again, a reminder day long past is not made up for - the 14th, 4 days gone - one 3 days gone is.
        $this->settings(['reminder_days' => [1, 7, 14]])->assertOk();
        $this->runOn($invoice, 18);
        $this->assertSame(1, $this->reminders($invoice));
        $this->settings(['reminder_days' => [15]])->assertOk();
        $this->runOn($invoice, 18);
        $this->assertSame(2, $this->reminders($invoice));
    }

    public function test_a_customer_without_an_e_mail_address_is_not_reminded(): void
    {
        $nadia        = $this->business->contacts()->create(['name' => 'Nadia Islam', 'role' => 'customer', 'customer_payment_terms' => 7]);
        $subscription = $this->invoiced($nadia);
        $invoice      = $this->invoiceOf($subscription);

        $this->runOn($invoice, 1);
        $this->assertSame(0, $this->reminders($invoice));
        Queue::assertNothingPushed();
        $this->assertSame('past_due', CustomerSubscription::find($subscription['id'])->dunning);
    }
}
