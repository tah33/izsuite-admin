<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\User\Contact;
use App\Models\User\CustomerSubscription;
use App\Models\User\Location;
use App\Models\User\SalesDocument;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use App\Services\Api\Subscriptions\CustomerSubscriptionCancellation;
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
 * Doc 20 Phase J2a: Subscriptions' standing, new and cancelled ones (20.35) -
 * Subscriptions by Status as the Subscriptions page names each standing, New
 * Subscriptions by source or period, Cancelled Subscriptions one by one and
 * Cancellation Reasons - at the user's locations, narrowed to a location or
 * plan, and counts in their summaries as counts on the page and in the PDF.
 */
class SubscriptionStatusReportsTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const SUBSCRIPTIONS = '/api/v1/subscriptions/subscriptions';

    /** December and January. */
    private const RANGE = ['range' => 'custom', 'date_from' => '2026-12-01', 'date_to' => '2027-01-31'];

    private const OVERDUE = 'Past due 35 days: invoice INV-00004, due on 9 Dec 2026, is unpaid.';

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
        Http::fake(['*/forms/chromium/convert/html' => Http::response('%PDF-1.7 fake', 200)]);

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
        $this->karim      = $this->business->contacts()->create(['name' => 'Karim Rahman', 'role' => 'customer', 'customer_payment_terms' => 90]);
        $this->nadia      = $this->business->contacts()->create(['name' => 'Nadia Islam', 'role' => 'customer', 'customer_payment_terms' => 90]);
        $support          = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Support Hours', 'unit' => 'Each', 'sale_price' => '1.00'])->id;

        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();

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

    /** $contact on $code at $location - Dhaka - from today, $status: made active by hand, unless a draft. */
    private function subscribe(string $letter, string $code, Contact $contact, ?Location $location = null, string $status = 'active'): void
    {
        $this->id[$letter] = $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => $contact->id, 'customer_plan_id' => $this->plans[$code], 'plan_version' => 1, 'location_id' => ($location ?? $this->dhaka)->id,
            'start_date' => app(BusinessCalendar::class)->today($this->business)->toDateString(), 'lines' => [['quantity' => null]],
            'invoice_method' => 'issue', 'status' => $status, 'agreed' => true,
        ])->assertCreated()->json('data.id');
    }

    /** Subscription $letter's $fields, as the app would have them. */
    private function set(string $letter, array $fields): void
    {
        CustomerSubscription::query()->whereKey($this->id[$letter])->update($fields);
    }

    /** A draft quotation to Nadia - its id. */
    private function quotation(): int
    {
        return $this->postJson('/api/v1/sales/quotations', [
            'contact_id' => $this->nadia->id, 'location_id' => $this->dhaka->id, 'document_date' => '2026-12-10', 'expiry_date' => '2027-01-09', 'currency' => 'USD',
            'lines'      => [['name' => 'Gold plan', 'quantity' => '1', 'unit_price' => '100.00']],
        ])->assertCreated()->json('data.id');
    }

    /** An opportunity of Karim's, in a pipeline of its own - its id. */
    private function opportunity(): int
    {
        $at       = ['created_at' => now(), 'updated_at' => now()];
        $pipeline = DB::table('crm_pipelines')->insertGetId(['workspace_id' => $this->business->id, 'name' => 'Sales', ...$at]);
        $stage    = DB::table('crm_stages')->insertGetId(['crm_pipeline_id' => $pipeline, 'name' => 'Won', ...$at]);

        return DB::table('crm_opportunities')->insertGetId([
            'workspace_id' => $this->business->id, 'name' => 'Euro support', 'contact_id' => $this->karim->id, 'pipeline_id' => $pipeline, 'stage_id' => $stage,
            'probability'  => 100, 'expected_value' => '100.00', 'currency' => 'EUR', 'expected_close_date' => '2026-12-10', ...$at,
        ]);
    }

    /**
     * On 20 Nov 2026 A, Karim on Gold. On 10 Dec B, Nadia on Gold from a quotation; C, Karim on Euro at Chittagong from a won
     * opportunity; S, Nadia on Gold from a sales order; G, Nadia on Gold at Chittagong; F, K, M and N, Karim on Gold. On 20 Dec
     * Karim asks in the portal for F to end on 14 Jan - "too EXPENSIVE". On 5 Jan D, Nadia on Gold from an online order; E,
     * Karim on Pounds from a trial; P, Karim on Pounds; H, I and J drafts - all invoiced that day but pounds. N expires on 9 Jan,
     * J - in its trial - is cancelled on 11 Jan, D at once on 12 Jan at Nadia's word - "Too expensive" - its unused days
     * credited, G on 13 Jan by the rules for its overdue invoices, F on 14 Jan, P on 15 Jan by the business with no reason
     * given. Today, 15 Jan: B Past Due, K paused, S suspended, M to be cancelled on 1 Mar, I in its trial, H a draft.
     */
    private function story(): void
    {
        $this->onDay('2026-11-20');
        $this->subscribe('A', 'GOLD', $this->karim);

        $this->onDay('2026-12-10');
        $this->subscribe('B', 'GOLD', $this->nadia);
        $this->subscribe('C', 'EURO', $this->karim, $this->chittagong);
        $this->subscribe('S', 'GOLD', $this->nadia);
        $this->subscribe('G', 'GOLD', $this->nadia, $this->chittagong);

        foreach (['F', 'K', 'M', 'N'] as $letter) {
            $this->subscribe($letter, 'GOLD', $this->karim);
        }

        $order = $this->quotation();
        SalesDocument::query()->whereKey($order)->update(['type' => 'sales_order']);
        $this->set('B', ['source_document_id' => $this->quotation()]);
        $this->set('S', ['source_document_id' => $order]);
        $this->set('C', ['opportunity_id' => $this->opportunity()]);

        $this->onDay('2026-12-20');
        $this->set('F', [
            'status'              => CustomerSubscription::CANCELLATION_SCHEDULED, 'cancels_on' => '2027-01-14', 'cancel_when' => CustomerSubscription::CANCEL_DATE,
            'cancel_reason'       => '  too   EXPENSIVE ', 'cancel_requested_by' => 'customer', 'cancel_from_portal' => true, 'cancel_scheduled_at' => now(),
        ]);

        $this->onDay('2027-01-05');
        $this->subscribe('D', 'GOLD', $this->nadia);
        $this->subscribe('E', 'POUNDS', $this->karim);
        $this->subscribe('P', 'POUNDS', $this->karim);
        $this->set('D', ['activation_source' => CustomerSubscription::SOURCE_ORDER]);
        $this->set('E', ['activation_source' => CustomerSubscription::SOURCE_TRIAL]);

        foreach (['H', 'I', 'J'] as $letter) {
            $this->subscribe($letter, 'GOLD', $this->karim, status: 'draft');
        }

        $this->app['auth']->forgetGuards();
        $this->artisan('customer-subscriptions:invoice')->assertSuccessful();
        Sanctum::actingAs($this->user);

        $this->onDay('2027-01-09');
        $this->set('N', ['status' => CustomerSubscription::EXPIRED, 'ended_at' => now(), 'end_reason' => 'Its term ended.', 'next_invoice_date' => null]);

        $this->onDay('2027-01-11');
        $this->set('J', ['status' => CustomerSubscription::CANCELLED, 'ended_at' => now(), 'end_reason' => 'Not wanted after its trial.']);

        $this->onDay('2027-01-12');
        $this->postJson(self::SUBSCRIPTIONS."/{$this->id['D']}/cancellation", ['when' => CustomerSubscription::CANCEL_NOW, 'reason' => 'Too expensive', 'requested_by' => 'customer', 'credit' => true])
            ->assertSuccessful();

        $this->onDay('2027-01-13');
        $this->set('G', ['dunning' => CustomerSubscription::PAST_DUE]);
        $this->assertTrue(app(CustomerSubscriptionCancellation::class)->cancelUnpaid($this->business, $this->id['G'], '2027-01-13', self::OVERDUE));

        $this->onDay('2027-01-14');
        $this->set('F', ['status' => CustomerSubscription::CANCELLED, 'ended_at' => now(), 'next_invoice_date' => null]);

        $this->onDay('2027-01-15');
        $this->set('P', ['status' => CustomerSubscription::CANCELLED, 'cancels_on' => '2027-01-15', 'cancel_when' => CustomerSubscription::CANCEL_NOW, 'cancel_requested_by' => 'business', 'cancel_scheduled_at' => now(), 'ended_at' => now(), 'next_invoice_date' => null]);
        $this->set('B', ['dunning' => CustomerSubscription::PAST_DUE]);
        $this->set('K', ['status' => CustomerSubscription::PAUSED]);
        $this->set('S', ['status' => CustomerSubscription::PAUSED, 'dunning' => CustomerSubscription::SUSPENDED]);
        $this->set('M', ['status' => CustomerSubscription::CANCELLATION_SCHEDULED, 'cancels_on' => '2027-03-01', 'cancel_when' => CustomerSubscription::CANCEL_DATE, 'cancel_reason' => 'Closing the office', 'cancel_requested_by' => 'customer', 'cancel_scheduled_at' => now()]);
        $this->set('I', ['status' => CustomerSubscription::TRIALING]);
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

    public function test_subscriptions_by_status_count_each_standing_as_the_subscriptions_page_names_it(): void
    {
        $this->story();

        $status = $this->report('subscription-status');
        $status->assertJsonPath('data.title', 'Subscriptions by Status')->assertJsonPath('data.period', 'As they stand on 15 Jan 2027');
        $this->assertSame([
            ['group' => 'Draft', 'subscriptions' => 1, 'share' => '6.7', 'mrr' => '0.00', 'link' => '/subscriptions?status=draft'],
            ['group' => 'Trialing', 'subscriptions' => 1, 'share' => '6.7', 'mrr' => '0.00', 'link' => '/subscriptions?status=trialing'],
            // A, C at 108.00 and E, pounds having no rate.
            ['group' => 'Active', 'subscriptions' => 3, 'share' => '20.0', 'mrr' => '208.00', 'link' => '/subscriptions?status=active'],
            ['group' => 'Past Due', 'subscriptions' => 1, 'share' => '6.7', 'mrr' => '100.00', 'link' => '/subscriptions?status=past_due'],
            // Paused, billing too.
            ['group' => 'Paused', 'subscriptions' => 1, 'share' => '6.7', 'mrr' => '0.00', 'link' => '/subscriptions?status=paused'],
            ['group' => 'Suspended', 'subscriptions' => 1, 'share' => '6.7', 'mrr' => '0.00', 'link' => '/subscriptions?status=suspended'],
            ['group' => 'Cancellation Scheduled', 'subscriptions' => 1, 'share' => '6.7', 'mrr' => '100.00', 'link' => '/subscriptions?status=cancellation_scheduled'],
            ['group' => 'Expired', 'subscriptions' => 1, 'share' => '6.7', 'mrr' => '0.00', 'link' => '/subscriptions?status=expired'],
            ['group' => 'Cancelled', 'subscriptions' => 5, 'share' => '33.3', 'mrr' => '0.00', 'link' => '/subscriptions?status=cancelled'],
        ], $this->rows($status, ['group', 'subscriptions', 'share', 'mrr', 'link']));
        $status->assertJsonPath('data.totals', ['group' => 'Total', 'subscriptions' => 15, 'share' => '100.0', 'mrr' => '408.00'])
            ->assertJsonPath('data.summary', [
                ['label' => 'Subscriptions', 'value' => '15', 'currency' => null, 'type' => 'number'],
                ['label' => 'Billed Now', 'value' => '5', 'currency' => null, 'type' => 'number'],
                ['label' => 'MRR', 'value' => '408.00', 'currency' => 'USD'],
            ])
            ->assertJsonPath('data.notes.2', '1 in a currency without a rate today is counted without its MRR.');

        // Narrowed to Gold: C, E and P not on it.
        $gold = $this->report('subscription-status', ['customer_plan_id' => $this->plans['GOLD']]);
        $gold->assertJsonPath('data.totals.subscriptions', 12)->assertJsonPath('data.totals.mrr', '300.00')->assertJsonPath('data.period', 'As they stand on 15 Jan 2027 · Gold (GOLD)');
        $this->assertSame([1, 1, 1, 1, 1, 1, 1, 1, 4], array_column($gold->json('data.rows'), 'subscriptions'));

        // The PDF shows the counts as counts.
        $this->get('/api/v1/reports/subscription-status/pdf', ['Accept' => 'application/json'])->assertOk();
        Http::assertSent(fn ($request) => str_contains($html = (string) collect($request->data())->firstWhere('filename', 'index.html')['contents'], '<span>Subscriptions</span><strong>15</strong>')
            && str_contains($html, '<span>Billed Now</span><strong>5</strong>') && ! str_contains($html, '<strong>$15'));

        // At Chittagong only: C and G.
        Sanctum::actingAs($this->member(['subscriptions.reports.view'], [$this->chittagong]));
        $this->assertSame([['group' => 'Active', 'subscriptions' => 1, 'mrr' => '108.00'], ['group' => 'Cancelled', 'subscriptions' => 1, 'mrr' => '0.00']],
            $this->rows($this->report('subscription-status'), ['group', 'subscriptions', 'mrr']));

        // Not for one who may not see Subscriptions' reports.
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.view', 'reports.view']));
        $this->report('subscription-status')->assertNotFound();
    }

    public function test_new_subscriptions_count_those_made_active_in_the_period_by_source_or_period(): void
    {
        $this->story();

        // A was made active in November; H, I and J never were.
        $new = $this->report('subscription-new');
        $new->assertJsonPath('data.title', 'New Subscriptions')->assertJsonPath('data.period', '01 Dec 2026 - 31 Jan 2027')->assertJsonPath('data.chart', null);
        $this->assertSame([
            // F, G, K, M, N - and P, pounds having no rate.
            ['group' => 'By hand', 'subscriptions' => 6, 'share' => '54.5', 'mrr' => '500.00'],
            ['group' => 'Online order', 'subscriptions' => 1, 'share' => '9.1', 'mrr' => '100.00'],
            ['group' => 'Quotation', 'subscriptions' => 1, 'share' => '9.1', 'mrr' => '100.00'],
            ['group' => 'Sales order', 'subscriptions' => 1, 'share' => '9.1', 'mrr' => '100.00'],
            ['group' => 'Trial', 'subscriptions' => 1, 'share' => '9.1', 'mrr' => '0.00'],
            ['group' => 'Won opportunity', 'subscriptions' => 1, 'share' => '9.1', 'mrr' => '108.00'],
        ], $this->rows($new, ['group', 'subscriptions', 'share', 'mrr']));
        $new->assertJsonPath('data.totals', ['group' => 'Total', 'subscriptions' => 11, 'share' => '100.0', 'mrr' => '908.00'])
            ->assertJsonPath('data.summary', [
                ['label' => 'New Subscriptions', 'value' => '11', 'currency' => null, 'type' => 'number'],
                ['label' => 'MRR Added', 'value' => '908.00', 'currency' => 'USD'],
            ])
            ->assertJsonPath('data.notes.2', '2 in a currency without a rate today are counted without its MRR.');

        // By month, every month of the range.
        $months = $this->report('subscription-new', ['group_by' => 'month']);
        $this->assertSame([[8, '72.7', '808.00'], [3, '27.3', '100.00']], array_map(fn (array $row) => [$row['subscriptions'], $row['share'], $row['mrr']], $months->json('data.rows')));
        $months->assertJsonPath('data.chart', ['label' => 'group', 'value' => 'subscriptions']);

        // By plan, and at Chittagong only.
        $this->assertSame([['Gold (GOLD)', 8], ['Pounds (POUNDS)', 2], ['Euro (EURO)', 1]], array_map(fn (array $row) => [$row['group'], $row['subscriptions']], $this->report('subscription-new', ['group_by' => 'plan'])->json('data.rows')));
        $this->report('subscription-new', ['location_id' => $this->chittagong->id])->assertJsonPath('data.totals.subscriptions', 2)->assertJsonPath('data.totals.mrr', '208.00');
    }

    public function test_cancelled_subscriptions_and_their_reasons_count_those_cancelled_having_been_active(): void
    {
        $this->story();

        $credit = SalesDocument::query()->whereKey(CustomerSubscription::query()->whereKey($this->id['D'])->value('cancel_credit_note_id'))->value('number');
        $this->assertNotNull($credit);

        // J, cancelled in its trial, and N, expired, are not here; nor M, to be cancelled.
        $cancelled = $this->report('subscription-cancellations');
        $cancelled->assertJsonPath('data.title', 'Cancelled Subscriptions');
        $this->assertSame([
            ['link' => "/subscriptions/{$this->id['D']}", 'customer' => 'Nadia Islam', 'plan' => 'Gold (GOLD)', 'asked_on' => '2027-01-12', 'ended_on' => '2027-01-12', 'asked_by' => 'Customer', 'reason' => 'Too expensive', 'days' => 7, 'credit' => $credit, 'mrr' => '100.00'],
            ['link' => "/subscriptions/{$this->id['G']}", 'customer' => 'Nadia Islam', 'plan' => 'Gold (GOLD)', 'asked_on' => '2027-01-13', 'ended_on' => '2027-01-13', 'asked_by' => 'Business, for overdue invoices', 'reason' => self::OVERDUE, 'days' => 34, 'credit' => null, 'mrr' => '100.00'],
            ['link' => "/subscriptions/{$this->id['F']}", 'customer' => 'Karim Rahman', 'plan' => 'Gold (GOLD)', 'asked_on' => '2026-12-20', 'ended_on' => '2027-01-14', 'asked_by' => 'Customer, in the portal', 'reason' => 'too EXPENSIVE', 'days' => 35, 'credit' => null, 'mrr' => '100.00'],
            ['link' => "/subscriptions/{$this->id['P']}", 'customer' => 'Karim Rahman', 'plan' => 'Pounds (POUNDS)', 'asked_on' => '2027-01-15', 'ended_on' => '2027-01-15', 'asked_by' => 'Business', 'reason' => '', 'days' => 10, 'credit' => null, 'mrr' => null],
        ], $this->rows($cancelled, ['link', 'customer', 'plan', 'asked_on', 'ended_on', 'asked_by', 'reason', 'days', 'credit', 'mrr']));
        $this->assertSame(CustomerSubscription::query()->whereKey($this->id['D'])->value('number'), $cancelled->json('data.rows.0.number'));
        $cancelled->assertJsonPath('data.totals', ['number' => 'Total', 'mrr' => '300.00'])
            ->assertJsonPath('data.summary', [
                ['label' => 'Cancelled', 'value' => '4', 'currency' => null, 'type' => 'number'],
                ['label' => 'MRR Lost', 'value' => '300.00', 'currency' => 'USD'],
                ['label' => 'Asked by Customers', 'value' => '2', 'currency' => null, 'type' => 'number'],
                ['label' => 'Average Days Active', 'value' => '22', 'currency' => null, 'type' => 'number'],
            ])
            ->assertJsonPath('data.notes.2', '1 in a currency without a rate today is listed without its MRR.');
        $this->assertSame(["/subscriptions/{$this->id['P']}"], array_column($this->report('subscription-cancellations', ['customer_plan_id' => $this->plans['POUNDS']])->json('data.rows'), 'link'));

        // One reason however it was typed; the rules' cancellations under one.
        $reasons = $this->report('subscription-cancellation-reasons');
        $this->assertSame([
            ['group' => 'Too expensive', 'subscriptions' => 2, 'share' => '50.0', 'customer' => 2, 'business' => 0, 'mrr' => '200.00'],
            ['group' => 'No reason given', 'subscriptions' => 1, 'share' => '25.0', 'customer' => 0, 'business' => 1, 'mrr' => '0.00'],
            ['group' => 'Overdue invoices', 'subscriptions' => 1, 'share' => '25.0', 'customer' => 0, 'business' => 1, 'mrr' => '100.00'],
        ], $this->rows($reasons, ['group', 'subscriptions', 'share', 'customer', 'business', 'mrr']));
        $reasons->assertJsonPath('data.totals', ['group' => 'Total', 'subscriptions' => 4, 'share' => '100.0', 'customer' => 2, 'business' => 2, 'mrr' => '300.00']);

        // In January's first week, none.
        $this->report('subscription-cancellation-reasons', ['date_to' => '2027-01-07'])->assertJsonPath('data.rows', [])->assertJsonPath('data.totals', []);
    }
}
