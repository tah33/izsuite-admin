<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\User\Contact;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\Location;
use App\Models\User\SalesDocumentLine;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use App\Services\Shared\BusinessCalendar;
use App\Support\Permissions;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 20 Phase J1: Subscriptions' recurring revenue reports (20.35) - MRR
 * Summary and MRR Movement from the subscriptions, the Subscription Revenue
 * Summary, Revenue by Customer and Revenue by Plan from the invoices the
 * Subscriptions app made less their credit notes, and the Billing Forecast
 * stepping each schedule - at the user's locations, narrowed to a location or
 * plan, under View Subscription Reports, exported under Export Subscription
 * Data.
 */
class SubscriptionRevenueReportsTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const SUBSCRIPTIONS = '/api/v1/subscriptions/subscriptions';

    /** December and January. */
    private const RANGE = ['range' => 'custom', 'date_from' => '2026-12-01', 'date_to' => '2027-01-31'];

    private User $user;

    private Workspace $business;

    private Location $dhaka;

    private Location $chittagong;

    private Contact $karim;

    private Contact $nadia;

    /** The plans' ids by code. */
    private array $plans = [];

    /** The subscriptions' ids by letter. */
    private array $id = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Mail::fake();

        $this->offerSalesLite();
        $subscriptions = Application::create(['app_key' => 'subscriptions', 'name' => 'Subscriptions', 'family_key' => 'subscriptions', 'edition' => 'full', 'category_id' => Application::sole()->category_id, 'sort_order' => 50, 'is_active' => true, 'status' => 'available']);
        $subscriptions->packages()->attach(Package::pluck('id'));

        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD', 'additional_currencies' => ['EUR', 'GBP']])->save();
        $this->business->package()->associate(Package::where('key', 'premium')->sole())->save();
        // Euros have a rate; pounds none.
        $this->business->exchangeRates()->create(['currency' => 'EUR', 'base_currency' => 'USD', 'rate' => '1.08', 'effective_date' => '2026-10-01']);

        $this->dhaka      = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK']);
        $this->chittagong = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Chittagong', 'code' => 'CTG']);
        $this->karim      = $this->business->contacts()->create(['name' => 'Karim Rahman', 'role' => 'customer', 'customer_payment_terms' => 30]);
        $this->nadia      = $this->business->contacts()->create(['name' => 'Nadia Islam', 'role' => 'customer', 'customer_payment_terms' => 30]);
        $support          = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Support Hours', 'unit' => 'Each', 'sale_price' => '1.00'])->id;
        $seat             = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Cloud Seat', 'unit' => 'Each', 'sale_price' => '1.00'])->id;
        $setup            = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Set-up', 'unit' => 'Each', 'sale_price' => '1.00'])->id;

        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();

        $fixed = fn (string $price) => [['item_id' => $support, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => $price]];

        // Gold: 100.00 a month - support at 50.00 and 5 seats at 10.00; Yearly: 1200.00 a year and 25.00 once to set it up;
        // Euro: 100.00 euros a month; Pounds: 50.00 pounds a month.
        $this->plan('GOLD', ['lines' => [
            ['item_id' => $support, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '50'],
            ['item_id' => $seat, 'billing_model' => 'per_unit', 'quantity' => '5', 'unit_price' => '10'],
        ]]);
        $this->plan('YEARLY', ['interval_unit' => 'year', 'lines' => [...$fixed('1200'),
            ['item_id' => $setup, 'billing_model' => 'one_time', 'charge_kind' => 'setup', 'quantity' => '1', 'unit_price' => '25']]]);
        $this->plan('EURO', ['currency' => 'EUR', 'lines' => $fixed('100')]);
        $this->plan('POUNDS', ['currency' => 'GBP', 'lines' => $fixed('50')]);
    }

    private function plan(string $code, array $fields): void
    {
        $this->plans[$code] = $this->postJson('/api/v1/subscriptions/plans', [
            'code' => $code, 'name' => ucfirst(strtolower($code)), 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active', ...$fields,
        ])->assertCreated()->json('data.id');
    }

    private function onDay(string $day): void
    {
        $this->travelTo(CarbonImmutable::parse("{$day} 10:00", app(BusinessCalendar::class)->timezone($this->business)));
    }

    /** $contact on $code at $location - Dhaka - from today, active, its invoices issued. */
    private function subscribe(string $code, Contact $contact, ?Location $location = null): int
    {
        return $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => $contact->id, 'customer_plan_id' => $this->plans[$code], 'plan_version' => 1, 'location_id' => ($location ?? $this->dhaka)->id,
            'start_date' => app(BusinessCalendar::class)->today($this->business)->toDateString(),
            'lines' => match ($code) {
                'GOLD'   => [['quantity' => null], ['quantity' => '5']],
                'YEARLY' => [['quantity' => null], ['quantity' => null]],
                default  => [['quantity' => null]],
            },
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

    /**
     * From 10 Dec 2026, invoiced by that day's run: A, Karim on Gold; B, Nadia on Yearly; C, Karim on Gold. From 5 Jan, invoiced
     * that day: E, Karim on Euro; F, Karim on Pounds - not invoiced, pounds having no rate; G, Karim on Gold at Chittagong. On
     * 10 Jan A's and C's second periods invoiced, then C cancelled. On 12 Jan A's second invoice credited 20.00 in Sales; G's
     * cancellation scheduled for 1 Mar. Today 15 Jan.
     */
    private function story(): void
    {
        $this->onDay('2026-12-10');
        $this->id['A'] = $this->subscribe('GOLD', $this->karim);
        $this->id['B'] = $this->subscribe('YEARLY', $this->nadia);
        $this->id['C'] = $this->subscribe('GOLD', $this->karim);
        $this->invoice();

        $this->onDay('2027-01-05');
        $this->id['E'] = $this->subscribe('EURO', $this->karim);
        $this->id['F'] = $this->subscribe('POUNDS', $this->karim);
        $this->id['G'] = $this->subscribe('GOLD', $this->karim, $this->chittagong);
        $this->invoice();

        $this->onDay('2027-01-10');
        $this->invoice();
        CustomerSubscription::query()->whereKey($this->id['C'])->update(['status' => CustomerSubscription::CANCELLED, 'ended_at' => now(), 'next_invoice_date' => null]);

        $this->onDay('2027-01-12');
        $invoice = CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $this->id['A'])->where('sequence', 1)->value('sales_document_id');
        $note    = $this->postJson("/api/v1/sales/invoices/{$invoice}/credit-notes", [
            'document_date' => '2027-01-12', 'reason' => 'Support not given',
            'lines'         => [['source_line_id' => SalesDocumentLine::query()->where('sales_document_id', $invoice)->orderBy('id')->value('id'), 'quantity' => '1', 'unit_price' => '20.00']],
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/sales/credit-notes/{$note}/issue")->assertOk();
        CustomerSubscription::query()->whereKey($this->id['G'])->update(['status' => CustomerSubscription::CANCELLATION_SCHEDULED, 'cancels_on' => '2027-03-01']);

        $this->onDay('2027-01-15');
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

    /** One who may use the business under $permissions, at $locations - every one, for none. */
    private function member(array $permissions, ?array $locations = null): User
    {
        $member = User::factory()->create();
        $row    = $this->business->members()->create(['user_id' => $member->id, 'status' => 'active', 'location_access' => $locations === null ? WorkspaceMember::ALL_LOCATIONS : 'selected',
            'role_id' => $this->business->roles()->create(['name' => 'Role '.$member->id, 'permissions' => Permissions::expand($permissions)])->id]);

        if ($locations !== null) {
            $row->locations()->sync(array_map(fn (Location $location) => $location->id, $locations));
        }

        return $member;
    }

    public function test_mrr_summary_and_movement_count_the_subscriptions_billed_now_and_those_made_active_and_ended(): void
    {
        $this->story();

        // Billed now: A and G on Gold, B yearly - 100.00 a month - and E's 100 euros at 1.08; F's pounds have no rate, C has ended.
        $this->assertSame([
            ['group' => 'Gold (GOLD)', 'subscriptions' => 2, 'mrr' => '200.00', 'arr' => '2400.00', 'share' => '49.0', 'average' => '100.00'],
            ['group' => 'Euro (EURO)', 'subscriptions' => 1, 'mrr' => '108.00', 'arr' => '1296.00', 'share' => '26.5', 'average' => '108.00'],
            ['group' => 'Yearly (YEARLY)', 'subscriptions' => 1, 'mrr' => '100.00', 'arr' => '1200.00', 'share' => '24.5', 'average' => '100.00'],
        ], $this->rows($mrr = $this->report('subscription-mrr'), ['group', 'subscriptions', 'mrr', 'arr', 'share', 'average']));
        $mrr->assertJsonPath('data.title', 'MRR Summary')->assertJsonPath('data.period', 'As they stand on 15 Jan 2027')
            ->assertJsonPath('data.rows.0.link', "/subscriptions/plans/{$this->plans['GOLD']}")
            ->assertJsonPath('data.totals', ['group' => 'Total', 'subscriptions' => 4, 'mrr' => '408.00', 'arr' => '4896.00', 'share' => '100.0', 'average' => '102.00'])
            ->assertJsonPath('data.summary.2', ['label' => 'Average per Customer', 'value' => '204.00', 'currency' => 'USD'])
            ->assertJsonPath('data.notes.2', '1 in a currency without a rate today is not counted.');

        $this->assertSame([['Karim Rahman', '308.00'], ['Nadia Islam', '100.00']], array_map(fn (array $row) => [$row['group'], $row['mrr']], $this->report('subscription-mrr', ['group_by' => 'customer'])->json('data.rows')));
        $this->assertSame([['Every month', '308.00'], ['Every year', '100.00']], array_map(fn (array $row) => [$row['group'], $row['mrr']], $this->report('subscription-mrr', ['group_by' => 'interval'])->json('data.rows')));
        $this->report('subscription-mrr', ['location_id' => $this->chittagong->id])->assertJsonPath('data.totals.mrr', '100.00');
        $this->report('subscription-mrr', ['customer_plan_id' => $this->plans['GOLD']])->assertJsonPath('data.totals.mrr', '200.00')->assertJsonPath('data.period', 'As they stand on 15 Jan 2027 · Gold (GOLD)');

        // December: A, B and C made active, 300.00 added; January: E, F - counted, without its MRR - and G, 208.00, and C ended.
        $this->assertSame([
            ['group' => 'Dec 2026', 'new' => 3, 'new_mrr' => '300.00', 'churned' => 0, 'churned_mrr' => '0.00', 'net' => '300.00'],
            ['group' => 'Jan 2027', 'new' => 3, 'new_mrr' => '208.00', 'churned' => 1, 'churned_mrr' => '100.00', 'net' => '108.00'],
        ], $this->rows($movement = $this->report('subscription-mrr-movement'), ['group', 'new', 'new_mrr', 'churned', 'churned_mrr', 'net']));
        $movement->assertJsonPath('data.totals', ['group' => 'Total', 'new' => 6, 'churned' => 1, 'new_mrr' => '508.00', 'churned_mrr' => '100.00', 'net' => '408.00'])
            ->assertJsonPath('data.summary.3', ['label' => 'MRR Now', 'value' => '408.00', 'currency' => 'USD'])
            ->assertJsonPath('data.chart', ['label' => 'group', 'value' => 'net'])
            ->assertJsonPath('data.notes.2', '1 in a currency without a rate today is counted without its MRR.');
        $this->report('subscription-mrr-movement', ['customer_plan_id' => $this->plans['GOLD']])->assertJsonPath('data.totals.new', 3)->assertJsonPath('data.totals.net', '200.00');
        $this->assertCount(62, $this->report('subscription-mrr-movement', ['group_by' => 'day'])->json('data.rows'));
        $this->report('subscription-mrr-movement', ['customer_plan_id' => 999999])->assertUnprocessable()->assertJsonValidationErrors(['customer_plan_id' => 'Choose one of your plans.']);
    }

    public function test_revenue_reports_count_the_recurring_invoices_less_their_credits_by_period_customer_and_plan(): void
    {
        $this->story();

        // December: A, B - 1200.00 and 25.00 once - and C; January: E at 1.08, G, and A's and C's second periods, A's credited 20.00.
        $this->assertSame([
            ['group' => 'Dec 2026', 'invoices' => 3, 'net' => '1425.00', 'average' => '475.00', 'credits' => '0.00', 'revenue' => '1425.00'],
            ['group' => 'Jan 2027', 'invoices' => 4, 'net' => '408.00', 'average' => '102.00', 'credits' => '20.00', 'revenue' => '388.00'],
        ], $this->rows($summary = $this->report('subscription-revenue-summary'), ['group', 'invoices', 'net', 'average', 'credits', 'revenue']));
        $summary->assertJsonPath('data.totals.invoices', 7)->assertJsonPath('data.totals.revenue', '1813.00')
            ->assertJsonPath('data.summary.3', ['label' => 'Average Invoice', 'value' => '261.86', 'currency' => 'USD'])
            ->assertJsonPath('data.chart', ['label' => 'group', 'value' => 'revenue']);
        $this->assertNotContains('tax', array_column($summary->json('data.columns'), 'key'));
        $this->report('subscription-revenue-summary', ['location_id' => $this->chittagong->id])->assertJsonPath('data.totals.invoices', 1)->assertJsonPath('data.totals.revenue', '100.00');

        $this->assertSame([
            ['group' => 'Nadia Islam', 'invoices' => 1, 'revenue' => '1225.00', 'link' => "/contacts/{$this->nadia->id}"],
            ['group' => 'Karim Rahman', 'invoices' => 6, 'revenue' => '588.00', 'link' => "/contacts/{$this->karim->id}"],
        ], $this->rows($this->report('subscription-revenue-by-customer'), ['group', 'invoices', 'revenue', 'link']));

        // By the plan each line was billed on: Yearly's set-up once; Gold's five periods less the credit.
        $this->assertSame([
            ['group' => 'Yearly (YEARLY)', 'subscriptions' => 1, 'recurring' => '1200.00', 'once' => '25.00', 'other' => '0.00', 'credits' => '0.00', 'revenue' => '1225.00'],
            ['group' => 'Gold (GOLD)', 'subscriptions' => 3, 'recurring' => '500.00', 'once' => '0.00', 'other' => '0.00', 'credits' => '20.00', 'revenue' => '480.00'],
            ['group' => 'Euro (EURO)', 'subscriptions' => 1, 'recurring' => '108.00', 'once' => '0.00', 'other' => '0.00', 'credits' => '0.00', 'revenue' => '108.00'],
        ], $this->rows($plans = $this->report('subscription-revenue-by-plan'), ['group', 'subscriptions', 'recurring', 'once', 'other', 'credits', 'revenue']));
        $plans->assertJsonPath('data.totals.subscriptions', 5)->assertJsonPath('data.totals.invoiced', '1833.00')->assertJsonPath('data.totals.revenue', '1813.00');

        // November: nothing, a quiet month shown.
        $this->report('subscription-revenue-summary', ['date_from' => '2026-11-01', 'date_to' => '2026-11-30'])->assertJsonPath('data.rows.0.group', 'Nov 2026')->assertJsonPath('data.totals.invoices', 0);
        $this->report('subscription-revenue-by-plan', ['date_from' => '2026-11-01', 'date_to' => '2026-11-30'])->assertJsonPath('data.rows', [])->assertJsonPath('data.totals', []);
    }

    public function test_the_billing_forecast_steps_each_schedule_and_who_sees_narrows_and_exports_them(): void
    {
        $this->story();

        // From today to March: A on 10 Feb and 10 Mar; E and G on 5 Feb - G's cancellation on 1 Mar ends it - E on 5 Mar.
        $forecast = ['range' => 'custom', 'date_from' => '2027-01-01', 'date_to' => '2027-03-31'];
        $this->assertSame([
            ['group' => 'Jan 2027', 'invoices' => 0, 'subscriptions' => 0, 'amount' => '0.00'],
            ['group' => 'Feb 2027', 'invoices' => 3, 'subscriptions' => 3, 'amount' => '308.00'],
            ['group' => 'Mar 2027', 'invoices' => 2, 'subscriptions' => 2, 'amount' => '208.00'],
        ], $this->rows($response = $this->report('subscription-billing-forecast', $forecast), ['group', 'invoices', 'subscriptions', 'amount']));
        $response->assertJsonPath('data.period', '15 Jan 2027 - 31 Mar 2027')
            ->assertJsonPath('data.totals', ['group' => 'Total', 'invoices' => 5, 'subscriptions' => 3, 'amount' => '516.00'])
            ->assertJsonPath('data.summary.0.value', '516.00')
            ->assertJsonPath('data.notes.2', '1 in a currency without a rate today is not counted.');
        $this->assertSame([['Gold (GOLD)', 3, '300.00'], ['Euro (EURO)', 2, '216.00']],
            array_map(fn (array $row) => [$row['group'], $row['invoices'], $row['amount']], $this->report('subscription-billing-forecast', [...$forecast, 'group_by' => 'plan'])->json('data.rows')));
        $this->report('subscription-billing-forecast', [...$forecast, 'customer_plan_id' => $this->plans['EURO']])->assertJsonPath('data.totals.amount', '216.00');
        // A range over: nothing to forecast.
        $this->report('subscription-billing-forecast', ['date_to' => '2026-12-31'])->assertJsonPath('data.rows', [])->assertJsonPath('data.notes.0', 'The range is over: choose one that ends today or later, to see what is still to be invoiced.');

        // The Reports page's Subscriptions group, and the plans to narrow them to.
        $this->assertSame(['MRR Summary', 'MRR Movement', 'Subscription Revenue Summary', 'Revenue by Plan', 'Revenue by Customer', 'Billing Forecast',
            'Subscriptions by Status', 'New Subscriptions', 'Cancelled Subscriptions', 'Cancellation Reasons', 'Churn Rate', 'Trial Conversion', 'Plan Changes', 'Upcoming Renewals', 'Recurring Invoices', 'Missed and Failed Invoicing', 'Unpaid Subscription Invoices', 'Past Due Subscriptions', 'Payment Failures', 'Credits and Refunds', 'Paused Subscriptions', 'Usage Summary'],
            collect($this->getJson('/api/v1/reports')->assertOk()->json('data'))->where('category', 'Subscriptions')->pluck('name')->values()->all());
        $this->getJson('/api/v1/reports/subscriptions/choices')->assertOk()
            ->assertJsonPath('data.plans', [['id' => $this->plans['EURO'], 'name' => 'Euro (EURO)'], ['id' => $this->plans['GOLD'], 'name' => 'Gold (GOLD)'],
                ['id' => $this->plans['POUNDS'], 'name' => 'Pounds (POUNDS)'], ['id' => $this->plans['YEARLY'], 'name' => 'Yearly (YEARLY)']]);

        // View Subscriptions alone: no reports. View Subscription Reports at Dhaka: Dhaka's, printed but not exported.
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.view', 'reports.view']));
        $this->assertSame([], collect($this->getJson('/api/v1/reports')->assertOk()->json('data'))->where('category', 'Subscriptions')->all());
        $this->report('subscription-mrr')->assertNotFound();
        $this->getJson('/api/v1/reports/subscriptions/choices')->assertForbidden();

        Sanctum::actingAs($this->member(['subscriptions.reports.view'], [$this->dhaka]));
        $this->report('subscription-mrr')->assertOk()->assertJsonPath('data.totals.mrr', '308.00');
        $this->report('subscription-revenue-summary')->assertJsonPath('data.totals.invoices', 6);
        $this->get('/api/v1/reports/subscription-mrr/export?'.http_build_query(self::RANGE), ['Accept' => 'application/json'])->assertForbidden();

        Sanctum::actingAs($this->member(['subscriptions.reports.view', 'subscriptions.reports.export']));
        $csv = $this->get('/api/v1/reports/subscription-revenue-summary/export?'.http_build_query(self::RANGE))->assertOk()->streamedContent();
        $this->assertStringContainsString('Total,7,1833.00,1833.00,261.86,20.00,1813.00', $csv);
    }
}
