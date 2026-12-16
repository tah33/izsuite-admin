<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionPaymentReport;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 20 Phase J3b: Subscriptions' payments, credits, pauses and usage
 * (20.35) - Payment Failures, Credits and Refunds, Paused Subscriptions and
 * Usage Summary - on stories told through the API and the schedule's runs,
 * under View Subscription Reports.
 */
class SubscriptionPaymentsAndUsageReportsTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const SUBSCRIPTIONS = '/api/v1/subscriptions/subscriptions';

    private User $user;

    private Workspace $business;

    private Location $dhaka;

    private PaymentAccount $bank;

    private int $support;

    /** The customers' ids by first name. */
    private array $contacts = [];

    /** The plans' ids by code. */
    private array $plans = [];

    /** The subscriptions' ids by name. */
    private array $id = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Mail::fake();
        // The PDFs e-mails carry.
        Http::fake(['*/forms/chromium/convert/html' => Http::response('%PDF-1.7 fake', 200)]);

        $this->offerSalesLite();
        $subscriptions = Application::create(['app_key' => 'subscriptions', 'name' => 'Subscriptions', 'family_key' => 'subscriptions', 'edition' => 'full', 'category_id' => Application::sole()->category_id, 'sort_order' => 50, 'is_active' => true, 'status' => 'available']);
        $subscriptions->packages()->attach(Package::pluck('id'));

        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD'])->save();
        $this->business->package()->associate(Package::where('key', 'premium')->sole())->save();

        $this->dhaka = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK']);
        $this->bank  = $this->business->paymentAccounts()->create(['type' => 'bank', 'name' => 'City Bank', 'currency' => 'USD', 'bank_name' => 'City Bank PLC', 'holder_name' => 'Billing Starter', 'account_number' => '1234567890', 'show_on_documents' => true]);

        // Karim and Rafiq pay in 10 days, Nadia in 30.
        foreach (['Karim' => ['Karim Rahman', 10], 'Nadia' => ['Nadia Islam', 30], 'Rafiq' => ['Rafiq Ahmed', 10]] as $first => [$name, $terms]) {
            $this->contacts[$first] = $this->business->contacts()->create(['name' => $name, 'role' => 'customer', 'customer_payment_terms' => $terms, 'email' => strtolower($first).'@example.test'])->id;
        }

        $this->support = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Support Hours', 'unit' => 'Each', 'sale_price' => '1.00'])->id;
        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();

        // Gold: 100.00 a month; Silver: 40.00 - each prorated at once, billed in advance.
        foreach (['GOLD' => '100', 'SILVER' => '40'] as $code => $price) {
            $this->plan($code, [['item_id' => $this->support, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => $price]]);
        }
    }

    private function plan(string $code, array $lines): void
    {
        $this->plans[$code] = $this->postJson('/api/v1/subscriptions/plans', [
            'code' => $code, 'name' => ucfirst(strtolower($code)), 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance',
            'proration' => 'immediate', 'status' => 'active', 'lines' => $lines,
        ])->assertCreated()->json('data.id');
    }

    private function onDay(string $day): void
    {
        $this->travelTo(CarbonImmutable::parse("{$day} 10:00", app(BusinessCalendar::class)->timezone($this->business)));
    }

    /** $first's subscription $name to $code - of $lines lines - at Dhaka from today, made active by hand, its invoices issued. */
    private function subscribe(string $name, string $code, string $first, int $lines = 1): void
    {
        $this->id[$name] = $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => $this->contacts[$first], 'customer_plan_id' => $this->plans[$code], 'plan_version' => 1, 'location_id' => $this->dhaka->id,
            'start_date' => app(BusinessCalendar::class)->today($this->business)->toDateString(), 'lines' => array_fill(0, $lines, ['quantity' => null]),
            'invoice_method' => 'issue', 'status' => 'active', 'agreed' => true,
        ])->assertCreated()->json('data.id');
    }

    /** The schedule's hourly run, as the scheduler runs it - no one signed in. */
    private function invoice(): void
    {
        $this->app['auth']->forgetGuards();
        $this->artisan('customer-subscriptions:invoice')->assertSuccessful();
        Sanctum::actingAs($this->user);
    }

    /** The invoice subscription $name's $sequence-th billing period - from 1 - is billed on. */
    private function invoiceOf(string $name, int $sequence = 1): SalesDocument
    {
        return SalesDocument::query()->findOrFail($this->periodOf($name, $sequence)->sales_document_id);
    }

    private function periodOf(string $name, int $sequence = 1): object
    {
        return DB::table('customer_subscription_periods')->where('customer_subscription_id', $this->id[$name])->where('kind', 'period')->where('sequence', $sequence - 1)->first();
    }

    /** $amount paid on $invoice into City Bank by cheque, today: its payment's id. */
    private function paid(SalesDocument $invoice, string $amount): int
    {
        return $this->postJson("/api/v1/sales/invoices/{$invoice->id}/payments", [
            'payment_date' => CarbonImmutable::now()->toDateString(), 'payment_account_id' => $this->bank->id, 'amount' => $amount, 'method' => 'cheque', 'reference' => 'CHQ-1',
        ])->assertCreated()->json('data.id');
    }

    private function number(string $name): string
    {
        return CustomerSubscription::query()->findOrFail($this->id[$name])->number;
    }

    private function report(string $key, array $query): TestResponse
    {
        return $this->getJson("/api/v1/reports/{$key}?".http_build_query($query));
    }

    /** Each row's $keys. */
    private function rows(TestResponse $response, array $keys): array
    {
        return array_map(fn (array $row) => array_combine($keys, array_map(fn (string $key) => $row[$key] ?? null, $keys)), $response->assertOk()->json('data.rows'));
    }

    private function november(array $query = []): array
    {
        return ['range' => 'custom', 'date_from' => '2026-11-01', 'date_to' => '2026-11-30', ...$query];
    }

    /** One who may use the business under $permissions, at every location. */
    private function member(array $permissions): User
    {
        $member = User::factory()->create();
        $this->business->members()->create(['user_id' => $member->id, 'status' => 'active', 'location_access' => WorkspaceMember::ALL_LOCATIONS,
            'role_id' => $this->business->roles()->create(['name' => 'Role '.$member->id, 'permissions' => Permissions::expand($permissions)])->id]);

        return $member;
    }

    public function test_payment_failures_list_payments_reversed_as_failed_and_reported_ones_not_received(): void
    {
        // 1 Nov 2026: A, Karim on Gold; B, Nadia on Silver; C, Rafiq on Gold - invoiced.
        $this->onDay('2026-11-01');
        $this->subscribe('A', 'GOLD', 'Karim');
        $this->subscribe('B', 'SILVER', 'Nadia');
        $this->subscribe('C', 'GOLD', 'Rafiq');
        $this->invoice();

        // 5 Nov: A's paid by cheque, and C's - twice over; 8 Nov: A's cheque bounced, and C's payment taken back as a mistake.
        $this->onDay('2026-11-05');
        $cheque  = $this->paid($this->invoiceOf('A'), '100.00');
        $mistake = $this->paid($this->invoiceOf('C'), '100.00');
        $this->onDay('2026-11-08');
        $this->postJson("/api/v1/sales/payments/{$cheque}/reverse", ['failed' => true, 'reason' => 'The cheque bounced.'])->assertOk();
        $this->postJson("/api/v1/sales/payments/{$mistake}/reverse", ['reason' => 'Recorded twice.'])->assertOk();

        // 10 Nov: Nadia says she paid B's through its link that day; 15 Nov: nothing came.
        $this->onDay('2026-11-10');
        $this->postJson("/api/v1/subscriptions/recurring-invoices/{$this->periodOf('B')->id}/payment-link")->assertOk();
        $this->post('/d/'.DocumentLink::query()->latest('id')->firstOrFail()->token.'/payment', ['amount' => '40.00', 'paid_on' => '2026-11-10', 'payment_account_id' => $this->bank->id, 'reference' => 'TRX-1', 'name' => 'Nadia']);
        $this->onDay('2026-11-15');
        $waiting = CustomerSubscriptionPaymentReport::query()->where('status', CustomerSubscriptionPaymentReport::REPORTED)->sole();
        $this->postJson("/api/v1/subscriptions/payment-reports/{$waiting->id}/not-received", ['reason' => 'Nothing reached the bank.'])->assertOk();

        // 18 Nov: A's paid again.
        $this->onDay('2026-11-18');
        $this->paid($this->invoiceOf('A'), '100.00');
        $this->onDay('2026-11-20');

        $failures = $this->report('subscription-payment-failures', $this->november());
        $failures->assertJsonPath('data.title', 'Payment Failures');
        $this->assertSame([
            [
                'invoice' => $this->invoiceOf('A')->number, 'day' => '2026-11-08', 'customer' => 'Karim Rahman', 'subscriptions' => $this->number('A'), 'what' => 'Payment reversed as failed',
                'paid_on' => '2026-11-05', 'amount' => '100.00', 'why' => 'The cheque bounced.', 'standing' => 'Paid', 'balance' => '0.00', 'link' => "/sales/invoices/{$this->invoiceOf('A')->id}",
            ],
            [
                'invoice' => $this->invoiceOf('B')->number, 'day' => '2026-11-15', 'customer' => 'Nadia Islam', 'subscriptions' => $this->number('B'), 'what' => 'Reported, not received',
                'paid_on' => '2026-11-10', 'amount' => '40.00', 'why' => 'Nothing reached the bank.', 'standing' => 'Not yet', 'balance' => '40.00', 'link' => "/sales/invoices/{$this->invoiceOf('B')->id}",
            ],
        ], $this->rows($failures, ['invoice', 'day', 'customer', 'subscriptions', 'what', 'paid_on', 'amount', 'why', 'standing', 'balance', 'link']));
        $failures->assertJsonPath('data.totals', ['invoice' => 'Total', 'amount' => '140.00', 'balance' => '40.00'])
            ->assertJsonPath('data.summary', [
                ['label' => 'Payment Failures', 'value' => '2', 'currency' => null, 'type' => 'number'],
                ['label' => 'Amount Failed', 'value' => '140.00', 'currency' => 'USD'],
                ['label' => 'Paid Since', 'value' => '1', 'currency' => null, 'type' => 'number'],
                ['label' => 'Still Due', 'value' => '40.00', 'currency' => 'USD'],
            ]);

        // Narrowed to a plan the invoice bills; and to days before either failed.
        $this->assertSame(['Reported, not received'], array_column($this->report('subscription-payment-failures', $this->november(['customer_plan_id' => $this->plans['SILVER']]))->json('data.rows'), 'what'));
        $this->report('subscription-payment-failures', $this->november(['date_to' => '2026-11-07']))->assertJsonCount(0, 'data.rows')->assertJsonPath('data.totals', []);
    }

    public function test_credits_and_refunds_show_what_made_each_credit_note_and_what_became_of_it(): void
    {
        // 1 Nov 2026: C, Rafiq on Gold; D, Karim on Gold; E, Nadia on Gold - invoiced, E's paid on 5 Nov.
        $this->onDay('2026-11-01');
        $this->subscribe('C', 'GOLD', 'Rafiq');
        $this->subscribe('D', 'GOLD', 'Karim');
        $this->subscribe('E', 'GOLD', 'Nadia');
        $this->invoice();
        $this->onDay('2026-11-05');
        $this->paid($this->invoiceOf('E'), '100.00');

        // 16 Nov: C cancelled now, its unused days credited; D moved down to Silver now.
        $this->onDay('2026-11-16');
        $this->postJson(self::SUBSCRIPTIONS."/{$this->id['C']}/cancellation", ['when' => 'now', 'reason' => 'Moving to another provider', 'requested_by' => 'customer', 'credit' => true])->assertSuccessful();
        $this->postJson(self::SUBSCRIPTIONS."/{$this->id['D']}/plan-changes", [
            'customer_plan_id' => $this->plans['SILVER'], 'plan_version' => 1, 'lines' => [['quantity' => null]], 'addons' => [], 'effective' => 'now', 'reason' => 'Fewer hours',
        ])->assertSuccessful();

        // 20 Nov: 30.00 credited in Sales on E's paid invoice, and 20.00 of it paid back.
        $this->onDay('2026-11-20');
        $paid = $this->invoiceOf('E');
        $note = $this->postJson("/api/v1/sales/invoices/{$paid->id}/credit-notes", [
            'document_date' => '2026-11-20', 'reason' => 'An outage', 'lines' => [['source_line_id' => $paid->lines()->value('id'), 'quantity' => '1', 'unit_price' => '30.00']],
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/sales/credit-notes/{$note}/issue")->assertOk();
        $this->postJson("/api/v1/sales/credit-notes/{$note}/refunds", ['payment_date' => '2026-11-20', 'payment_account_id' => $this->bank->id, 'amount' => '20.00', 'method' => 'bank_transfer'])->assertCreated();

        // By month: C's unused 15 of 30 days, D's on Gold - each taken off its unpaid invoice - and E's.
        $quarter = ['range' => 'custom', 'date_from' => '2026-10-01', 'date_to' => '2026-12-31'];
        $credits = $this->report('subscription-credits', $quarter);
        $credits->assertJsonPath('data.title', 'Credits and Refunds');
        $this->assertSame([
            ['group' => 'Oct 2026', 'notes' => 0, 'credited' => '0.00', 'applied' => '0.00', 'refunded' => '0.00', 'left' => '0.00'],
            ['group' => 'Nov 2026', 'notes' => 3, 'credited' => '130.00', 'applied' => '100.00', 'refunded' => '20.00', 'left' => '10.00'],
            ['group' => 'Dec 2026', 'notes' => 0, 'credited' => '0.00', 'applied' => '0.00', 'refunded' => '0.00', 'left' => '0.00'],
        ], $this->rows($credits, ['group', 'notes', 'credited', 'applied', 'refunded', 'left']));
        $credits->assertJsonPath('data.totals', ['group' => 'Total', 'notes' => 3, 'credited' => '130.00', 'applied' => '100.00', 'refunded' => '20.00', 'left' => '10.00'])
            ->assertJsonPath('data.summary', [
                ['label' => 'Credit Notes', 'value' => '3', 'currency' => null, 'type' => 'number'],
                ['label' => 'Credited', 'value' => '130.00', 'currency' => 'USD'],
                ['label' => 'Refunded', 'value' => '20.00', 'currency' => 'USD'],
                ['label' => 'Left as Credit', 'value' => '10.00', 'currency' => 'USD'],
            ])
            ->assertJsonPath('data.chart', ['label' => 'group', 'value' => 'credited']);

        // By what made them, and by customer: the most credited first.
        $this->assertSame([
            ['group' => 'Cancellation', 'notes' => 1, 'credited' => '50.00', 'applied' => '50.00', 'refunded' => '0.00', 'left' => '0.00'],
            ['group' => 'Downgrade', 'notes' => 1, 'credited' => '50.00', 'applied' => '50.00', 'refunded' => '0.00', 'left' => '0.00'],
            ['group' => 'Made in Sales', 'notes' => 1, 'credited' => '30.00', 'applied' => '0.00', 'refunded' => '20.00', 'left' => '10.00'],
        ], $this->rows($this->report('subscription-credits', [...$quarter, 'group_by' => 'reason']), ['group', 'notes', 'credited', 'applied', 'refunded', 'left']));
        $this->assertSame([['Karim Rahman', '50.00', "/contacts/{$this->contacts['Karim']}"], ['Rafiq Ahmed', '50.00', "/contacts/{$this->contacts['Rafiq']}"], ['Nadia Islam', '30.00', "/contacts/{$this->contacts['Nadia']}"]],
            array_map(fn (array $row) => [$row['group'], $row['credited'], $row['link']], $this->report('subscription-credits', [...$quarter, 'group_by' => 'customer'])->json('data.rows')));

        // Narrowed to Silver: none credited invoices billing it.
        $this->report('subscription-credits', [...$quarter, 'customer_plan_id' => $this->plans['SILVER']])->assertJsonPath('data.totals.notes', 0);
    }

    public function test_paused_subscriptions_and_the_usage_summary(): void
    {
        // Usage: API Calls, 100 included in Metered's 50.00 a month, then 0.50 each - its usage billed on the next period's invoice.
        $this->onDay('2026-10-01');
        $calls = $this->postJson('/api/v1/subscriptions/usage-metrics', ['code' => 'CALLS', 'name' => 'API Calls', 'unit' => 'call'])->assertCreated()->json('data.id');
        $this->plan('METERED', [
            ['item_id' => $this->support, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '50'],
            ['item_id' => $this->support, 'billing_model' => 'metered', 'usage_metric_id' => $calls, 'included_quantity' => '100', 'unit_price' => '0.50'],
        ]);
        $this->subscribe('I', 'METERED', 'Karim', 2);
        $this->invoice();
        $use = fn (string $name, string $day, string $quantity) => $this->postJson(self::SUBSCRIPTIONS."/{$this->id[$name]}/usage", ['usage_metric_id' => $calls, 'used_on' => $day, 'quantity' => $quantity])->assertCreated()->json('data.id');

        // October: 150 and 50 calls approved as recorded, 30 more reversed before they were billed - 100 over, billed on 1 Nov.
        $this->onDay('2026-10-28');
        $use('I', '2026-10-10', '150');
        $use('I', '2026-10-20', '50');
        $this->postJson('/api/v1/subscriptions/usage/'.$use('I', '2026-10-25', '30').'/reverse', ['reason' => 'A test run.'])->assertOk();

        // 1 Nov: F, Karim on Gold; G, Nadia on Gold; H, Rafiq on Gold; J, Nadia on Metered; K, Rafiq on Silver - invoiced with I's second period.
        $this->onDay('2026-11-01');
        $this->subscribe('F', 'GOLD', 'Karim');
        $this->subscribe('G', 'GOLD', 'Nadia');
        $this->subscribe('H', 'GOLD', 'Rafiq');
        $this->subscribe('J', 'METERED', 'Nadia', 2);
        $this->subscribe('K', 'SILVER', 'Rafiq');
        $this->invoice();

        // Pauses: F from 5 Nov, to resume on 25 Nov, resumed by hand on 15 Nov; H from 10 Nov until resumed;
        // K from 12 Nov, cancelled while paused on 16 Nov; G from 18 Nov, billed on, its access suspended.
        $pause = fn (string $name, array $data) => $this->postJson(self::SUBSCRIPTIONS."/{$this->id[$name]}/pause", $data)->assertSuccessful();
        $this->onDay('2026-11-05');
        $pause('F', ['reason' => 'Travelling', 'billing' => 'stop', 'access' => 'keep', 'resumes_on' => '2026-11-25']);
        $this->onDay('2026-11-10');
        $pause('H', ['reason' => 'Closed for renovation', 'billing' => 'stop', 'access' => 'keep']);

        // 12 Nov - November's usage: 80 calls approved; 20 recorded by one who may not approve, waiting; 10 so recorded and rejected; J's 40.
        $this->onDay('2026-11-12');
        $use('I', '2026-11-05', '80');
        $use('J', '2026-11-12', '40');
        Sanctum::actingAs($this->member(['subscriptions.usage.record']));
        $use('I', '2026-11-06', '20');
        $rejected = $use('I', '2026-11-07', '10');
        Sanctum::actingAs($this->user);
        $this->postJson("/api/v1/subscriptions/usage/{$rejected}/reject", ['reason' => 'Counted twice.'])->assertOk();
        $pause('K', ['reason' => 'Moving office', 'billing' => 'stop', 'access' => 'keep']);

        $this->onDay('2026-11-15');
        $this->deleteJson(self::SUBSCRIPTIONS."/{$this->id['F']}/pause")->assertSuccessful();
        $this->onDay('2026-11-16');
        $this->postJson(self::SUBSCRIPTIONS."/{$this->id['K']}/cancellation", ['when' => 'now', 'reason' => 'Not coming back', 'requested_by' => 'customer', 'credit' => false])->assertOk();
        $this->onDay('2026-11-18');
        $pause('G', ['reason' => 'Card expired', 'billing' => 'continue', 'access' => 'suspend']);
        $this->onDay('2026-11-20');

        $keys   = ['number', 'customer', 'standing', 'paused', 'resumes', 'days', 'billing', 'access', 'why', 'mrr', 'link'];
        $pauses = $this->report('subscription-pauses', $this->november());
        $pauses->assertJsonPath('data.title', 'Paused Subscriptions');
        $this->assertSame([
            [$this->number('F'), 'Karim Rahman', 'Resumed', '2026-11-05', '2026-11-15', 10, 'Stopped', 'Kept', 'Travelling', null, "/subscriptions/{$this->id['F']}"],
            [$this->number('H'), 'Rafiq Ahmed', 'Paused', '2026-11-10', null, 11, 'Stopped', 'Kept', 'Closed for renovation', '100.00', "/subscriptions/{$this->id['H']}"],
            [$this->number('K'), 'Rafiq Ahmed', 'Ended', '2026-11-12', null, 5, 'Stopped', 'Kept', 'Moving office', null, "/subscriptions/{$this->id['K']}"],
            [$this->number('G'), 'Nadia Islam', 'Paused', '2026-11-18', null, 3, 'Going on', 'Suspended', 'Card expired', null, "/subscriptions/{$this->id['G']}"],
        ], array_map('array_values', $this->rows($pauses, $keys)));
        $pauses->assertJsonPath('data.totals', ['number' => 'Total', 'mrr' => '100.00'])
            ->assertJsonPath('data.summary', [
                ['label' => 'Paused Now', 'value' => '2', 'currency' => null, 'type' => 'number'],
                ['label' => 'Begun in Period', 'value' => '4', 'currency' => null, 'type' => 'number'],
                ['label' => 'MRR Paused', 'value' => '100.00', 'currency' => 'USD'],
            ]);
        // From 15 Nov: H still paused, begun before; F's and K's over.
        $later = $this->report('subscription-pauses', $this->november(['date_from' => '2026-11-15']));
        $this->assertSame([$this->number('H'), $this->number('G')], array_column($later->json('data.rows'), 'number'));
        $later->assertJsonPath('data.summary.1.value', '1');

        // Usage from October: I's October usage invoiced, 100.00 over Metered's included 100 charged on 1 Nov; November's approved, waiting, rejected.
        $usage  = $this->report('subscription-usage', ['range' => 'custom', 'date_from' => '2026-10-01', 'date_to' => '2026-11-30']);
        $amount = ['pending', 'approved', 'invoiced', 'rejected', 'reversed', 'charged'];
        $usage->assertJsonPath('data.title', 'Usage Summary');
        $this->assertSame([
            ['group' => 'API Calls (call)', 'pending' => '20.000', 'approved' => '120.000', 'invoiced' => '200.000', 'rejected' => '10.000', 'reversed' => '30.000', 'charged' => '50.00'],
        ], $this->rows($usage, ['group', ...$amount]));
        $usage->assertJsonPath('data.totals', ['group' => 'Total', 'charged' => '50.00'])
            ->assertJsonPath('data.summary', [
                ['label' => 'Usage Records', 'value' => '7', 'currency' => null, 'type' => 'number'],
                ['label' => 'Pending Approval', 'value' => '1', 'currency' => null, 'type' => 'number'],
                ['label' => 'Rejected or Reversed', 'value' => '2', 'currency' => null, 'type' => 'number'],
                ['label' => 'Charged in Period', 'value' => '50.00', 'currency' => 'USD'],
            ]);
        $this->assertSame(['group', 'pending', 'approved', 'invoiced', 'rejected', 'reversed', 'charged'], array_column($usage->json('data.columns'), 'key'));

        // By customer, and metric.
        $this->assertSame([
            ['group' => 'Karim Rahman', 'metric' => 'API Calls (call)', 'pending' => '20.000', 'approved' => '80.000', 'invoiced' => '200.000', 'rejected' => '10.000', 'reversed' => '30.000', 'charged' => '50.00'],
            ['group' => 'Nadia Islam', 'metric' => 'API Calls (call)', 'pending' => '0.000', 'approved' => '40.000', 'invoiced' => '0.000', 'rejected' => '0.000', 'reversed' => '0.000', 'charged' => '0.00'],
        ], $this->rows($this->report('subscription-usage', ['range' => 'custom', 'date_from' => '2026-10-01', 'date_to' => '2026-11-30', 'group_by' => 'customer']), ['group', 'metric', ...$amount]));

        // Not for one who may not see Subscriptions' reports.
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.view', 'reports.view']));
        $this->report('subscription-usage', $this->november())->assertNotFound();
    }
}
