<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\User\CustomerSubscription;
use App\Models\User\Location;
use App\Models\User\SalesDocument;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use App\Repositories\User\CustomerSubscriptionSettingRepository;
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
 * Doc 20 Phase J3a: Subscriptions' invoicing and what is owed (20.35) -
 * Recurring Invoices, Missed and Failed Invoicing, Unpaid Subscription
 * Invoices by customer and subscription, and Past Due Subscriptions - on
 * invoices the schedule's runs made, reminded and dunned, under View
 * Subscription Reports.
 */
class SubscriptionInvoicingReportsTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const SUBSCRIPTIONS = '/api/v1/subscriptions/subscriptions';

    /** October and November. */
    private const RANGE = ['range' => 'custom', 'date_from' => '2026-10-01', 'date_to' => '2026-11-30'];

    private User $user;

    private Workspace $business;

    private Location $dhaka;

    /** The customers by first name. */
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
        // The invoices' PDFs, which their e-mails and reminders carry.
        Http::fake(['*/forms/chromium/convert/html' => Http::response('%PDF-1.7 fake', 200)]);

        $this->offerSalesLite();
        $subscriptions = Application::create(['app_key' => 'subscriptions', 'name' => 'Subscriptions', 'family_key' => 'subscriptions', 'edition' => 'full', 'category_id' => Application::sole()->category_id, 'sort_order' => 50, 'is_active' => true, 'status' => 'available']);
        $subscriptions->packages()->attach(Package::pluck('id'));

        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD', 'additional_currencies' => ['EUR', 'GBP']])->save();
        $this->business->package()->associate(Package::where('key', 'premium')->sole())->save();
        // Euros have a rate; pounds none.
        $this->business->exchangeRates()->create(['currency' => 'EUR', 'base_currency' => 'USD', 'rate' => '1.08', 'effective_date' => '2026-09-01']);

        $this->dhaka = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK']);

        // Karim and Rafiq pay in 10 days, Nadia in 30.
        foreach (['Karim' => ['Karim Rahman', 10], 'Nadia' => ['Nadia Islam', 30], 'Rafiq' => ['Rafiq Ahmed', 10]] as $first => [$name, $terms]) {
            $this->contacts[$first] = $this->business->contacts()->create(['name' => $name, 'role' => 'customer', 'customer_payment_terms' => $terms, 'email' => strtolower($first).'@example.test']);
        }

        $support = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Support Hours', 'unit' => 'Each', 'sale_price' => '1.00'])->id;

        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();
        // A missed invoice made as a draft to review; suspended after 15 days Past Due; reminded 1, 7 and 14 days after its due day, as by default.
        app(CustomerSubscriptionSettingRepository::class)->save($this->business, ['missed_invoices' => 'draft', 'suspend_after_days' => 15]);

        // Gold: 100.00 a month; Euro: 100.00 euros a month; Pounds: 50.00 pounds a month.
        foreach (['GOLD' => ['USD', '100'], 'EURO' => ['EUR', '100'], 'POUNDS' => ['GBP', '50']] as $code => [$currency, $price]) {
            $this->plans[$code] = $this->postJson('/api/v1/subscriptions/plans', [
                'code' => $code, 'name' => ucfirst(strtolower($code)), 'currency' => $currency, 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active',
                'lines' => [['item_id' => $support, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => $price]],
            ])->assertCreated()->json('data.id');
        }
    }

    private function onDay(string $day): void
    {
        $this->travelTo(CarbonImmutable::parse("{$day} 10:00", app(BusinessCalendar::class)->timezone($this->business)));
    }

    /** $first's subscription to $code at Dhaka from today, made active by hand, its invoices made $method. */
    private function subscribe(string $name, string $code, string $first, string $method = 'issue'): void
    {
        $this->id[$name] = $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => $this->contacts[$first]->id, 'customer_plan_id' => $this->plans[$code], 'plan_version' => 1, 'location_id' => $this->dhaka->id,
            'start_date' => app(BusinessCalendar::class)->today($this->business)->toDateString(), 'lines' => [['quantity' => null]],
            'invoice_method' => $method, 'status' => 'active', 'agreed' => true,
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
        return SalesDocument::query()->findOrFail(DB::table('customer_subscription_periods')->where('customer_subscription_id', $this->id[$name])->where('sequence', $sequence - 1)->value('sales_document_id'));
    }

    private function number(string $name): string
    {
        return CustomerSubscription::query()->findOrFail($this->id[$name])->number;
    }

    /**
     * 1 Oct 2026: D, Rafiq on Gold, invoiced by that day's run. 1 Nov: A, Karim on Gold; B, Nadia on Gold; E, Nadia on Euro, its
     * invoices e-mailed; H, Karim on Gold; invoiced with D's second period that day - D Past Due for its October invoice, 21 days,
     * and suspended - then B's paid and H's voided. 5 Nov: C, Nadia on Gold, its day missed. 8 Nov: F, Karim on Pounds; that day's
     * run makes C's invoice late, as a draft, and fails F's - pounds have no rate - tried again on 12, 18 and 25 Nov, on which runs
     * A's and D's November invoices are reminded, A Past Due from 12 Nov. Today, 25 Nov.
     */
    private function story(): void
    {
        $this->onDay('2026-10-01');
        $this->subscribe('D', 'GOLD', 'Rafiq');
        $this->invoice();

        $this->onDay('2026-11-01');
        $this->subscribe('A', 'GOLD', 'Karim');
        $this->subscribe('B', 'GOLD', 'Nadia');
        $this->subscribe('E', 'EURO', 'Nadia', 'issue_email');
        $this->subscribe('H', 'GOLD', 'Karim');
        $this->invoice();
        $this->invoiceOf('B')->forceFill(['balance_due' => '0.00', 'amount_paid' => '100.00', 'payment_status' => 'paid'])->save();
        $this->invoiceOf('H')->forceFill(['status' => 'void', 'status_reason' => 'Billed in error.'])->save();

        $this->onDay('2026-11-05');
        $this->subscribe('C', 'GOLD', 'Nadia');

        foreach (['2026-11-08', '2026-11-12', '2026-11-18', '2026-11-25'] as $day) {
            $this->onDay($day);

            if ($day === '2026-11-08') {
                $this->subscribe('F', 'POUNDS', 'Karim');
            }

            $this->invoice();
        }
    }

    private function report(string $key, array $query = []): TestResponse
    {
        return $this->getJson("/api/v1/reports/{$key}?".http_build_query([...self::RANGE, ...$query]));
    }

    /** Each row's $keys. */
    private function rows(TestResponse $response, array $keys): array
    {
        return array_map(fn (array $row) => array_combine($keys, array_map(fn (string $key) => $row[$key] ?? null, $keys)), $response->assertOk()->json('data.rows'));
    }

    public function test_recurring_invoices_list_each_invoice_made_and_missed_and_failed_invoicing_those_late_or_failing(): void
    {
        $this->story();

        // The invoices by their days, then as they were made.
        $made = collect([
            ['D', 1, 'Issued', '100.00', '100.00'], ['D', 2, 'Issued', '100.00', '100.00'], ['A', 1, 'Issued', '100.00', '100.00'], ['B', 1, 'Issued', '100.00', '0.00'],
            ['E', 1, 'Issued, e-mailed', '108.00', '108.00'], ['H', 1, 'Void', '100.00', null], ['C', 1, 'Draft', '100.00', null],
        ])->map(fn (array $row) => [$this->invoiceOf($row[0], $row[1]), ...$row])
            ->sortBy(fn (array $row) => [substr((string) $row[0]->document_date, 0, 10), $row[0]->id])
            ->map(fn (array $row) => [
                'link' => "/sales/invoices/{$row[0]->id}", 'number' => $row[0]->number ?? 'Draft', 'billing' => $this->number($row[1])."/{$row[2]}",
                'status' => $row[3], 'total' => $row[4], 'balance' => $row[5],
            ])->values()->all();

        $invoices = $this->report('subscription-invoices');
        $invoices->assertJsonPath('data.title', 'Recurring Invoices');
        $this->assertSame($made, $this->rows($invoices, ['link', 'number', 'billing', 'status', 'total', 'balance']));
        $this->assertSame(['2026-10-01', '2026-11-01', '2026-11-01', '2026-11-01', '2026-11-01', '2026-11-01', '2026-11-08'], array_column($invoices->json('data.rows'), 'date'));
        $invoices->assertJsonPath('data.totals', ['number' => 'Total', 'total' => '508.00', 'balance' => '408.00'])
            ->assertJsonPath('data.summary', [
                ['label' => 'Invoices Issued', 'value' => '5', 'currency' => null, 'type' => 'number'],
                ['label' => 'Invoiced', 'value' => '508.00', 'currency' => 'USD'],
                ['label' => 'Balance Due', 'value' => '408.00', 'currency' => 'USD'],
                ['label' => 'Drafts to Review', 'value' => '1', 'currency' => null, 'type' => 'number'],
            ]);

        // Narrowed to the plan billed on: E's alone.
        $this->assertSame(["/sales/invoices/{$this->invoiceOf('E')->id}"], array_column($this->report('subscription-invoices', ['customer_plan_id' => $this->plans['EURO']])->json('data.rows'), 'link'));

        // C's first period made on 8 Nov, its 5th missed, as a draft; F's failing, tried on each of four runs.
        $issues = $this->report('subscription-invoicing-issues');
        $this->assertSame([
            [
                'billing' => $this->number('C').'/1', 'customer' => 'Nadia Islam', 'due' => '2026-11-05', 'made' => '2026-11-08', 'invoice' => $this->invoiceOf('C')->number ?? 'Draft',
                'outcome' => 'Made late, as a draft', 'attempts' => 1, 'note' => 'Made as a draft for review: its day was missed.', 'link' => "/subscriptions/{$this->id['C']}",
            ],
            [
                'billing' => $this->number('F').'/1', 'customer' => 'Karim Rahman', 'due' => '2026-11-08', 'made' => null, 'invoice' => '',
                'outcome' => 'Failed', 'attempts' => 4, 'note' => DB::table('customer_subscription_periods')->where('customer_subscription_id', $this->id['F'])->value('note'), 'link' => "/subscriptions/{$this->id['F']}",
            ],
        ], $this->rows($issues, ['billing', 'customer', 'due', 'made', 'invoice', 'outcome', 'attempts', 'note', 'link']));
        $this->assertNotSame('', $issues->json('data.rows.1.note'));
        $issues->assertJsonPath('data.summary', [
            ['label' => 'Made Late', 'value' => '1', 'currency' => null, 'type' => 'number'],
            ['label' => 'Made as Drafts', 'value' => '1', 'currency' => null, 'type' => 'number'],
            ['label' => 'Failed', 'value' => '1', 'currency' => null, 'type' => 'number'],
        ]);
        $this->report('subscription-invoicing-issues', ['customer_plan_id' => $this->plans['POUNDS']])->assertJsonPath('data.rows.0.outcome', 'Failed')->assertJsonCount(1, 'data.rows');
    }

    public function test_unpaid_invoices_are_aged_and_past_due_subscriptions_show_what_they_owe(): void
    {
        $this->story();

        // As they stand on 25 Nov: D's October invoice 45 days overdue and its November one 14; A's 14; E's not due until 1 Dec, in euros at 1.08.
        $unpaid = $this->report('subscription-unpaid');
        $unpaid->assertJsonPath('data.period', 'As they stand on 25 Nov 2026');
        $this->assertSame([
            ['group' => 'Rafiq Ahmed', 'invoices' => 2, 'not_due' => '0.00', 'days_30' => '100.00', 'days_60' => '100.00', 'days_90' => '0.00', 'older' => '0.00', 'total' => '200.00'],
            ['group' => 'Nadia Islam', 'invoices' => 1, 'not_due' => '108.00', 'days_30' => '0.00', 'days_60' => '0.00', 'days_90' => '0.00', 'older' => '0.00', 'total' => '108.00'],
            ['group' => 'Karim Rahman', 'invoices' => 1, 'not_due' => '0.00', 'days_30' => '100.00', 'days_60' => '0.00', 'days_90' => '0.00', 'older' => '0.00', 'total' => '100.00'],
        ], $this->rows($unpaid, ['group', 'invoices', 'not_due', 'days_30', 'days_60', 'days_90', 'older', 'total']));
        $unpaid->assertJsonPath('data.totals', ['group' => 'Total', 'invoices' => 4, 'not_due' => '108.00', 'days_30' => '200.00', 'days_60' => '100.00', 'days_90' => '0.00', 'older' => '0.00', 'total' => '408.00'])
            ->assertJsonPath('data.summary', [
                ['label' => 'Unpaid', 'value' => '408.00', 'currency' => 'USD'],
                ['label' => 'Overdue', 'value' => '300.00', 'currency' => 'USD'],
                ['label' => 'Unpaid Invoices', 'value' => '4', 'currency' => null, 'type' => 'number'],
            ]);
        $this->assertSame([[$this->number('D'), 2, '200.00', "/subscriptions/{$this->id['D']}"], [$this->number('E'), 1, '108.00', "/subscriptions/{$this->id['E']}"], [$this->number('A'), 1, '100.00', "/subscriptions/{$this->id['A']}"]],
            array_map(fn (array $row) => [$row['group'], $row['invoices'], $row['total'], $row['link']], $this->report('subscription-unpaid', ['group_by' => 'subscription'])->json('data.rows')));

        // D suspended on 1 Nov, Past Due from 12 Oct; A Past Due from 12 Nov - each reminded three times for its November invoice.
        $pastDue = $this->report('subscription-past-due');
        $pastDue->assertJsonPath('data.title', 'Past Due Subscriptions');
        $this->assertSame([
            ['link' => "/subscriptions/{$this->id['D']}", 'standing' => 'Suspended', 'since' => '2026-10-12', 'days' => 45, 'invoices' => 2, 'overdue' => '200.00', 'reminders' => 3, 'suspended' => '2026-11-01', 'mrr' => '100.00'],
            ['link' => "/subscriptions/{$this->id['A']}", 'standing' => 'Past Due', 'since' => '2026-11-12', 'days' => 14, 'invoices' => 1, 'overdue' => '100.00', 'reminders' => 3, 'suspended' => null, 'mrr' => '100.00'],
        ], $this->rows($pastDue, ['link', 'standing', 'since', 'days', 'invoices', 'overdue', 'reminders', 'suspended', 'mrr']));
        $pastDue->assertJsonPath('data.totals', ['number' => 'Total', 'invoices' => 3, 'overdue' => '300.00', 'reminders' => 6, 'mrr' => '200.00'])
            ->assertJsonPath('data.summary', [
                ['label' => 'Past Due', 'value' => '1', 'currency' => null, 'type' => 'number'],
                ['label' => 'Suspended', 'value' => '1', 'currency' => null, 'type' => 'number'],
                ['label' => 'Amount Overdue', 'value' => '300.00', 'currency' => 'USD'],
                ['label' => 'MRR at Risk', 'value' => '200.00', 'currency' => 'USD'],
            ])
            ->assertJsonPath('data.notes.1', "Its rules, in Settings → Customer Subscriptions: payment reminders 1, 7 and 14 days after an invoice's due day; suspended after 15 days Past Due; never cancelled for it.");

        // Not for one who may not see Subscriptions' reports.
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.view', 'reports.view']));
        $this->report('subscription-past-due')->assertNotFound();
    }

    /** One who may use the business under $permissions, at every location. */
    private function member(array $permissions): User
    {
        $member = User::factory()->create();
        $this->business->members()->create(['user_id' => $member->id, 'status' => 'active', 'location_access' => WorkspaceMember::ALL_LOCATIONS,
            'role_id' => $this->business->roles()->create(['name' => 'Role '.$member->id, 'permissions' => Permissions::expand($permissions)])->id]);

        return $member;
    }
}
