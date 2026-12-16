<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\User\Contact;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionChange;
use App\Models\User\Location;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use App\Services\Shared\BusinessCalendar;
use App\Support\Permissions;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 20 Phase J2b: Subscriptions' churn, trials, plan changes and renewals
 * (20.35) - Churn Rate by month, Trial Conversion by month and plan, Plan
 * Changes by the plans changed from and to, and Upcoming Renewals from today
 * - narrowed to a plan, under View Subscription Reports.
 */
class SubscriptionChurnReportsTest extends TestCase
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

    private Contact $karim;

    private Contact $nadia;

    /** The plans' ids by code. */
    private array $plans = [];

    /** The subscriptions' ids by name. */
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

        $this->dhaka = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK']);
        $this->karim = $this->business->contacts()->create(['name' => 'Karim Rahman', 'role' => 'customer', 'customer_payment_terms' => 90]);
        $this->nadia = $this->business->contacts()->create(['name' => 'Nadia Islam', 'role' => 'customer', 'customer_payment_terms' => 90]);
        $support     = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Support Hours', 'unit' => 'Each', 'sale_price' => '1.00'])->id;

        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();

        // Gold: 100.00 a month; Silver: 40.00 a month; Euro: 100.00 euros a month; Pounds: 50.00 pounds a month.
        foreach (['GOLD' => ['USD', '100'], 'SILVER' => ['USD', '40'], 'EURO' => ['EUR', '100'], 'POUNDS' => ['GBP', '50']] as $code => [$currency, $price]) {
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

    /** $contact on $code at Dhaka from today, $status: made active by hand, unless a draft. */
    private function subscribe(string $name, string $code, Contact $contact, string $status = 'active'): void
    {
        $this->id[$name] = $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => $contact->id, 'customer_plan_id' => $this->plans[$code], 'plan_version' => 1, 'location_id' => $this->dhaka->id,
            'start_date' => app(BusinessCalendar::class)->today($this->business)->toDateString(), 'lines' => [['quantity' => null]],
            'invoice_method' => 'issue', 'status' => $status, 'agreed' => true,
        ])->assertCreated()->json('data.id');
    }

    private function set(string $name, array $fields): void
    {
        CustomerSubscription::query()->whereKey($this->id[$name])->update($fields);
    }

    /** A trial of $contact's on $code begun today. */
    private function trial(string $name, string $code, Contact $contact): void
    {
        $this->subscribe($name, $code, $contact, 'draft');
        $this->set($name, ['status' => CustomerSubscription::TRIALING, 'trial_started_at' => now()]);
    }

    /** Made active today, from its trial. */
    private function converted(string $name): void
    {
        $this->set($name, ['status' => CustomerSubscription::ACTIVE, 'activated_at' => now(), 'activation_source' => CustomerSubscription::SOURCE_TRIAL]);
    }

    /**
     * From 20 Nov 2026 A, B and C on Gold, and E on Euro; B cancelled on 10 Dec, C expired on 5 Jan. D on Gold from 10 Dec,
     * cancelled on 12 Jan; F on Pounds from 10 Jan. Trials: T1 on Gold from 5 Dec, made active on 19 Dec; T2 on Euro from
     * 8 Dec, ended unconverted on 22 Dec; T3 on Gold from 3 Jan, still in it; T4 on Gold from 6 Jan, made active on 13 Jan.
     * Today, 15 Jan.
     */
    private function story(): void
    {
        $this->onDay('2026-11-20');
        $this->subscribe('A', 'GOLD', $this->karim);
        $this->subscribe('B', 'GOLD', $this->nadia);
        $this->subscribe('C', 'GOLD', $this->karim);
        $this->subscribe('E', 'EURO', $this->karim);

        $this->onDay('2026-12-05');
        $this->trial('T1', 'GOLD', $this->karim);
        $this->onDay('2026-12-08');
        $this->trial('T2', 'EURO', $this->nadia);
        $this->onDay('2026-12-10');
        $this->subscribe('D', 'GOLD', $this->nadia);
        $this->set('B', ['status' => CustomerSubscription::CANCELLED, 'ended_at' => now()]);
        $this->onDay('2026-12-19');
        $this->converted('T1');
        $this->onDay('2026-12-22');
        $this->set('T2', ['status' => CustomerSubscription::EXPIRED, 'ended_at' => now(), 'end_reason' => 'Its trial ended without being made active.']);

        $this->onDay('2027-01-03');
        $this->trial('T3', 'GOLD', $this->nadia);
        $this->onDay('2027-01-05');
        $this->set('C', ['status' => CustomerSubscription::EXPIRED, 'ended_at' => now()]);
        $this->onDay('2027-01-06');
        $this->trial('T4', 'GOLD', $this->karim);
        $this->onDay('2027-01-10');
        $this->subscribe('F', 'POUNDS', $this->karim);
        $this->onDay('2027-01-12');
        $this->set('D', ['status' => CustomerSubscription::CANCELLED, 'ended_at' => now()]);
        $this->onDay('2027-01-13');
        $this->converted('T4');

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

    /** Subscription $name's plan changed from $from to $to on $day, $status: each period's charges before and after, and the billing taken. */
    private function change(string $name, int $number, string $from, string $to, string $day, array $fields = []): void
    {
        DB::table('customer_subscription_changes')->insert([
            'workspace_id' => $this->business->id, 'customer_subscription_id' => $this->id[$name], 'number' => $number, 'kind' => CustomerSubscriptionChange::KIND_PLAN,
            'status'       => CustomerSubscriptionChange::APPLIED, 'effective' => 'now', 'effective_on' => $day, 'proration' => 'none', 'lines' => '[]',
            'from_plan_id' => $this->plans[$from], 'to_plan_id' => $this->plans[$to], 'applied_at' => "{$day} 04:00:00", 'created_at' => now(), 'updated_at' => now(), ...$fields,
        ]);
    }

    public function test_churn_rate_counts_each_month_and_trial_conversion_how_each_trial_went(): void
    {
        $this->story();

        // December: A, B, C and E active as it began; D and T1 new; B cancelled. January: A, C, E, D and T1; F and T4 new; C and D ended.
        $churn = $this->report('subscription-churn');
        $churn->assertJsonPath('data.title', 'Churn Rate')->assertJsonPath('data.chart', ['label' => 'group', 'value' => 'ended']);
        $this->assertSame([
            ['group' => 'Dec 2026', 'start' => 4, 'new' => 2, 'ended' => 1, 'end' => 5, 'churn' => '25.0', 'mrr_start' => '408.00', 'mrr_lost' => '100.00', 'mrr_churn' => '24.5'],
            ['group' => 'Jan 2027', 'start' => 5, 'new' => 2, 'ended' => 2, 'end' => 5, 'churn' => '40.0', 'mrr_start' => '508.00', 'mrr_lost' => '200.00', 'mrr_churn' => '39.4'],
        ], $this->rows($churn, ['group', 'start', 'new', 'ended', 'end', 'churn', 'mrr_start', 'mrr_lost', 'mrr_churn']));
        $churn->assertJsonPath('data.totals', ['group' => 'Total', 'start' => 4, 'new' => 4, 'ended' => 3, 'end' => 5, 'churn' => '75.0', 'mrr_start' => '408.00', 'mrr_lost' => '300.00', 'mrr_churn' => '73.5'])
            ->assertJsonPath('data.summary', [
                ['label' => 'Customer Churn', 'value' => '75.0', 'currency' => null, 'type' => 'percent'],
                ['label' => 'MRR Churn', 'value' => '73.5', 'currency' => null, 'type' => 'percent'],
                ['label' => 'Ended', 'value' => '3', 'currency' => null, 'type' => 'number'],
                ['label' => 'MRR Lost', 'value' => '300.00', 'currency' => 'USD'],
            ])
            ->assertJsonPath('data.notes.2', '1 in a currency without a rate today is counted without its MRR.');

        // Narrowed to Euro: E alone, none ended.
        $this->assertSame([[1, 0, 0, 1, '0.0'], [1, 0, 0, 1, '0.0']], array_map(fn (array $row) => [$row['start'], $row['new'], $row['ended'], $row['end'], $row['churn']],
            $this->report('subscription-churn', ['customer_plan_id' => $this->plans['EURO']])->json('data.rows')));

        // T1 made active in 14 days, T2 not, T3 still in its trial, T4 made active in 7.
        $trials = $this->report('subscription-trials');
        $this->assertSame([
            ['group' => 'Dec 2026', 'trials' => 2, 'converted' => 1, 'lost' => 1, 'trialing' => 0, 'rate' => '50.0', 'average' => '14.0'],
            ['group' => 'Jan 2027', 'trials' => 2, 'converted' => 1, 'lost' => 0, 'trialing' => 1, 'rate' => '100.0', 'average' => '7.0'],
        ], $this->rows($trials, ['group', 'trials', 'converted', 'lost', 'trialing', 'rate', 'average']));
        $trials->assertJsonPath('data.totals', ['group' => 'Total', 'trials' => 4, 'converted' => 2, 'lost' => 1, 'trialing' => 1, 'rate' => '66.7', 'average' => '10.5'])
            ->assertJsonPath('data.summary.2', ['label' => 'Conversion Rate', 'value' => '66.7', 'currency' => null, 'type' => 'percent'])
            ->assertJsonPath('data.chart', ['label' => 'group', 'value' => 'trials']);
        $this->assertSame([['Gold (GOLD)', 3, 2, 0, 1], ['Euro (EURO)', 1, 0, 1, 0]], array_map(fn (array $row) => [$row['group'], $row['trials'], $row['converted'], $row['lost'], $row['trialing']],
            $this->report('subscription-trials', ['group_by' => 'plan'])->json('data.rows')));

        // Not for one who may not see Subscriptions' reports.
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.view', 'reports.view']));
        $this->report('subscription-churn')->assertNotFound();
    }

    public function test_plan_changes_count_those_applied_in_the_period_by_the_plans_changed_from_and_to(): void
    {
        $this->story();

        // A from Silver to Gold on 15 Dec; D from Gold to Silver on 5 Jan; T1 from Silver to Gold billed yearly, 1200.00, on 8 Jan.
        $this->change('A', 1, 'SILVER', 'GOLD', '2026-12-15', ['direction' => CustomerSubscriptionChange::UPGRADE, 'from_amount' => '40.00', 'to_amount' => '100.00']);
        $this->change('D', 1, 'GOLD', 'SILVER', '2027-01-05', ['direction' => CustomerSubscriptionChange::DOWNGRADE, 'from_amount' => '100.00', 'to_amount' => '40.00']);
        $this->change('T1', 1, 'SILVER', 'GOLD', '2027-01-08', ['direction' => CustomerSubscriptionChange::UPGRADE, 'from_amount' => '40.00', 'to_amount' => '1200.00', 'to_interval_unit' => 'year', 'to_interval_count' => 1, 'to_timing' => 'advance']);
        // Not counted: one before the range, one scheduled, one of quantities.
        $this->change('A', 2, 'GOLD', 'SILVER', '2026-11-25', ['direction' => CustomerSubscriptionChange::DOWNGRADE, 'from_amount' => '100.00', 'to_amount' => '40.00']);
        $this->change('E', 1, 'EURO', 'EURO', '2027-01-20', ['status' => CustomerSubscriptionChange::SCHEDULED, 'applied_at' => null]);
        $this->change('C', 1, 'GOLD', 'GOLD', '2026-12-20', ['kind' => CustomerSubscriptionChange::KIND_QUANTITY]);

        $changes = $this->report('subscription-plan-changes');
        $changes->assertJsonPath('data.title', 'Plan Changes');
        $this->assertSame([
            ['group' => 'Silver (SILVER) → Gold (GOLD)', 'changes' => 2, 'upgrades' => 2, 'downgrades' => 0, 'mrr' => '120.00'],
            ['group' => 'Gold (GOLD) → Silver (SILVER)', 'changes' => 1, 'upgrades' => 0, 'downgrades' => 1, 'mrr' => '-60.00'],
        ], $this->rows($changes, ['group', 'changes', 'upgrades', 'downgrades', 'mrr']));
        $changes->assertJsonPath('data.totals', ['group' => 'Total', 'changes' => 3, 'upgrades' => 2, 'downgrades' => 1, 'mrr' => '60.00'])
            ->assertJsonPath('data.summary.3', ['label' => 'Net MRR Change', 'value' => '60.00', 'currency' => 'USD']);

        // Narrowed to a plan: the changes from or to it.
        $this->report('subscription-plan-changes', ['customer_plan_id' => $this->plans['SILVER']])->assertJsonPath('data.totals.changes', 3);
        $this->report('subscription-plan-changes', ['customer_plan_id' => $this->plans['EURO']])->assertJsonPath('data.rows', [])->assertJsonPath('data.totals', []);
    }

    public function test_upcoming_renewals_list_the_terms_ending_from_today(): void
    {
        $this->story();

        $this->set('A', ['term_periods' => 12, 'renewal' => 'automatic', 'renews_on' => '2027-02-20']);
        $this->set('E', ['term_periods' => 12, 'renewal' => 'manual', 'term_number' => 1, 'renewed_term' => 1, 'renewal_price' => 'current', 'renews_on' => '2027-03-10']);
        $this->set('T1', ['term_periods' => 3, 'renewal' => 'manual', 'term_number' => 1, 'renews_on' => '2027-02-05']);
        $this->set('F', ['term_periods' => 6, 'renewal' => 'fixed_term', 'renews_on' => '2027-03-01']);
        $this->set('T4', ['term_periods' => 3, 'renewal' => 'automatic', 'renews_on' => '2027-02-10', 'status' => CustomerSubscription::CANCELLATION_SCHEDULED, 'cancels_on' => '2027-02-01']);
        // B, cancelled, and C, expired: not here.
        $this->set('B', ['term_periods' => 12, 'renewal' => 'automatic', 'renews_on' => '2027-02-15']);
        $this->set('C', ['term_periods' => 12, 'renewal' => 'automatic', 'renews_on' => '2027-01-10']);

        $renewals = $this->report('subscription-renewals', ['date_from' => '2027-01-01', 'date_to' => '2027-03-31']);
        $this->assertSame([
            // T4 by the day it is to be cancelled, before its renewal.
            ['link' => "/subscriptions/{$this->id['T4']}", 'renews' => '2027-02-01', 'renewal' => 'Ends: cancellation scheduled', 'price' => '', 'mrr' => '100.00'],
            ['link' => "/subscriptions/{$this->id['T1']}", 'renews' => '2027-02-05', 'renewal' => 'Waiting for confirmation', 'price' => 'Its price kept', 'mrr' => '100.00'],
            ['link' => "/subscriptions/{$this->id['A']}", 'renews' => '2027-02-20', 'renewal' => 'By itself', 'price' => 'Its price kept', 'mrr' => '100.00'],
            ['link' => "/subscriptions/{$this->id['F']}", 'renews' => '2027-03-01', 'renewal' => 'Ends with its term', 'price' => '', 'mrr' => null],
            ['link' => "/subscriptions/{$this->id['E']}", 'renews' => '2027-03-10', 'renewal' => 'Confirmed', 'price' => "Its plan's current price", 'mrr' => '108.00'],
        ], $this->rows($renewals, ['link', 'renews', 'renewal', 'price', 'mrr']));
        $renewals->assertJsonPath('data.totals', ['number' => 'Total', 'mrr' => '408.00'])
            ->assertJsonPath('data.summary', [
                ['label' => 'Renewing', 'value' => '2', 'currency' => null, 'type' => 'number'],
                ['label' => 'To Confirm', 'value' => '1', 'currency' => null, 'type' => 'number'],
                ['label' => 'Ending', 'value' => '2', 'currency' => null, 'type' => 'number'],
                ['label' => 'MRR Renewing', 'value' => '208.00', 'currency' => 'USD'],
            ])
            ->assertJsonPath('data.notes.2', '1 in a currency without a rate today is listed without its MRR.');

        // Narrowed to Euro; and a range already over.
        $this->assertSame(["/subscriptions/{$this->id['E']}"], array_column($this->report('subscription-renewals', ['date_from' => '2027-01-01', 'date_to' => '2027-03-31', 'customer_plan_id' => $this->plans['EURO']])->json('data.rows'), 'link'));
        $this->report('subscription-renewals', ['date_from' => '2026-12-01', 'date_to' => '2026-12-31'])->assertJsonPath('data.rows', [])
            ->assertJsonPath('data.notes.0', 'The range is over: choose one that ends today or later, to see the terms still to end.');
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
