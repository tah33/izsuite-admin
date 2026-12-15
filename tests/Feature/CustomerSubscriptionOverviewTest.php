<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\User\Contact;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionPause;
use App\Models\User\Location;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use App\Services\Shared\BusinessCalendar;
use App\Support\Permissions;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 20 Phase I1: the Subscriptions Overview (20.4) and the Dashboard's
 * Subscriptions card (20.32). MRR and ARR from the subscriptions billed now,
 * each at its interval and today's rate; how many run, are to be cancelled,
 * in a trial, paused, Past Due and suspended; those made active and ended in
 * the period, the MRR each adds or takes, and the churn rate; the invoices
 * issued, missed periods caught up and failures; terms ending soon, the
 * longest Past Due and the top plans - at the user's locations, under View
 * Subscriptions.
 */
class CustomerSubscriptionOverviewTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const OVERVIEW = '/api/v1/subscriptions/overview';

    private const SUBSCRIPTIONS = '/api/v1/subscriptions/subscriptions';

    private User $user;

    private Workspace $business;

    private Location $dhaka;

    private Location $chittagong;

    private Contact $karim;

    private Contact $nadia;

    /** The plans' ids by code. */
    private array $plans = [];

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
        // Karim pays in 7 days, so Karim's invoices of 10 Dec are overdue by 5 Jan's run; Nadia in 45, Nadia's not by today.
        $this->karim      = $this->business->contacts()->create(['name' => 'Karim Rahman', 'role' => 'customer', 'customer_payment_terms' => 7]);
        $this->nadia      = $this->business->contacts()->create(['name' => 'Nadia Islam', 'role' => 'customer', 'customer_payment_terms' => 45]);
        $support          = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Support Hours', 'unit' => 'Each', 'sale_price' => '1.00'])->id;
        $seat             = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Cloud Seat', 'unit' => 'Each', 'sale_price' => '1.00'])->id;

        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();

        $fixed = fn (string $price) => [['item_id' => $support, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => $price]];

        // Gold: 100.00 a month - support at 50.00 and 5 seats at 10.00 - on a 2-month term renewed by itself; Manual, 40.00 a
        // month on a 2-month term renewed as confirmed; 1200.00 a year; 30.00 a week; 100.00 euros a month; 50.00 pounds a month.
        $this->plan('GOLD', ['term_periods' => 2, 'renewal' => 'automatic', 'lines' => [
            ['item_id' => $support, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '50'],
            ['item_id' => $seat, 'billing_model' => 'per_unit', 'quantity' => '5', 'unit_price' => '10'],
        ]]);
        $this->plan('MANUAL', ['term_periods' => 2, 'renewal' => 'manual', 'lines' => $fixed('40')]);
        $this->plan('YEARLY', ['interval_unit' => 'year', 'lines' => $fixed('1200')]);
        $this->plan('WEEKLY', ['interval_unit' => 'week', 'lines' => $fixed('30')]);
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

    /** $contact - Karim - on $code at $location - Dhaka - from today, active, its invoices issued; or as $fields say. */
    private function subscribe(string $code, ?Contact $contact = null, ?Location $location = null, array $fields = []): int
    {
        return $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => ($contact ?? $this->karim)->id, 'customer_plan_id' => $this->plans[$code], 'plan_version' => 1, 'location_id' => ($location ?? $this->dhaka)->id,
            'start_date' => app(BusinessCalendar::class)->today($this->business)->toDateString(),
            'lines' => $code === 'GOLD' ? [['quantity' => null], ['quantity' => '5']] : [['quantity' => null]],
            'invoice_method' => 'issue', 'status' => 'active', 'agreed' => true, ...$fields,
        ])->assertCreated()->json('data.id');
    }

    /** The schedule's hourly run, as the scheduler runs it - no one signed in. */
    private function invoice(): void
    {
        $this->app['auth']->forgetGuards();
        $this->artisan('customer-subscriptions:invoice')->assertSuccessful();
        Sanctum::actingAs($this->user);
    }

    private function set(int $id, array $fields): void
    {
        CustomerSubscription::query()->whereKey($id)->update($fields);
    }

    /** Subscription $id paused from today, its billing going on or stopped. */
    private function pause(int $id, string $billing): void
    {
        $this->set($id, ['status' => CustomerSubscription::PAUSED]);
        CustomerSubscriptionPause::query()->forceCreate(['workspace_id' => $this->business->id, 'customer_subscription_id' => $id, 'paused_on' => now()->toDateString(),
            'reason' => 'Asked to', 'billing' => $billing, 'access' => CustomerSubscriptionPause::KEEP]);
    }

    /**
     * From 10 Dec 2026, invoiced by that day's run: A, Karim on Gold - Past Due by 5 Jan's run; B, Nadia on Yearly - its cancellation
     * to come; C, Karim on Gold - cancelled on 10 Jan; J, K and M, Nadia on Gold - paused on 12 Jan, J's billing going on, K's
     * stopped, M suspended for an invoice overdue since 2 Jan; P, Nadia on Manual. O, Nadia's trial from 20 Dec, expired on
     * 3 Jan without becoming active. From 5 Jan, invoiced that day: D, Nadia on Weekly; E, Karim on Euro; F, Karim on Pounds -
     * failing, pounds having no rate; G, Karim on Gold at Chittagong. From 8 Jan, I: Karim on Gold after a trial from 25 Dec -
     * missed by the run until 10 Jan's. On 12 Jan, Nadia's trial H, and a draft. All at Dhaka but G; today 15 Jan.
     *
     * @return array<string, int>
     */
    private function story(): array
    {
        $this->onDay('2026-12-10');
        $id = [];

        foreach (['A' => ['GOLD', $this->karim], 'B' => ['YEARLY', $this->nadia], 'C' => ['GOLD', $this->karim], 'J' => ['GOLD', $this->nadia],
            'K' => ['GOLD', $this->nadia], 'M' => ['GOLD', $this->nadia], 'P' => ['MANUAL', $this->nadia]] as $key => [$code, $contact]) {
            $id[$key] = $this->subscribe($code, $contact);
        }
        $this->invoice();

        $this->onDay('2026-12-20');
        $id['O'] = $this->subscribe('GOLD', $this->nadia, null, ['status' => 'draft']);
        $this->set($id['O'], ['status' => CustomerSubscription::TRIALING, 'trial_started_at' => now(), 'trial_end_date' => '2027-01-03']);

        $this->onDay('2027-01-03');
        $this->set($id['O'], ['status' => CustomerSubscription::EXPIRED, 'ended_at' => now()]);

        $this->onDay('2027-01-05');
        $id['D'] = $this->subscribe('WEEKLY', $this->nadia);
        $id['E'] = $this->subscribe('EURO');
        $id['F'] = $this->subscribe('POUNDS');
        $id['G'] = $this->subscribe('GOLD', null, $this->chittagong);
        $this->invoice();

        $this->onDay('2027-01-08');
        $id['I'] = $this->subscribe('GOLD');
        $this->set($id['I'], ['trial_started_at' => '2026-12-25 09:00:00']);

        $this->onDay('2027-01-10');
        $this->invoice();
        $this->set($id['C'], ['status' => CustomerSubscription::CANCELLED, 'ended_at' => now(), 'next_invoice_date' => null]);

        $this->onDay('2027-01-12');
        $this->pause($id['J'], CustomerSubscriptionPause::CONTINUE);
        $this->pause($id['K'], CustomerSubscriptionPause::STOP);
        $this->pause($id['M'], CustomerSubscriptionPause::STOP);
        $this->set($id['M'], ['dunning' => CustomerSubscription::SUSPENDED, 'past_due_on' => '2027-01-02']);
        $this->set($id['B'], ['status' => CustomerSubscription::CANCELLATION_SCHEDULED, 'cancels_on' => '2027-06-01']);
        $id['H'] = $this->subscribe('GOLD', $this->nadia, null, ['status' => 'draft']);
        $this->set($id['H'], ['status' => CustomerSubscription::TRIALING, 'trial_started_at' => now(), 'trial_end_date' => '2027-01-26']);
        $this->subscribe('GOLD', null, null, ['status' => 'draft']);

        $this->onDay('2027-01-15');

        return $id;
    }

    /** One who may use the business under $permissions. */
    private function member(array $permissions): User
    {
        $member = User::factory()->create();
        $this->business->members()->create(['user_id' => $member->id, 'status' => 'active', 'location_access' => WorkspaceMember::ALL_LOCATIONS,
            'role_id' => $this->business->roles()->create(['name' => 'Role '.$member->id, 'permissions' => Permissions::expand($permissions)])->id]);

        return $member;
    }

    public function test_the_overview_counts_mrr_and_churn_now_and_in_the_period_at_the_users_locations(): void
    {
        $id = $this->story();

        $january = $this->getJson(self::OVERVIEW)->assertOk()
            ->assertJsonPath('data.from', '2027-01-01')
            ->assertJsonPath('data.to', '2027-01-31')
            ->assertJsonPath('data.currency', 'USD')
            // Billed now: A, G, I and J (paused, billed) 100.00 each, B 1200.00 a year, D 30.00 a week, E 100 euros at 1.08,
            // P 40.00 - F's pounds without a rate, counted apart. Not C (cancelled), K (paused, unbilled), M (suspended), H (a trial).
            ->assertJsonPath('data.mrr', ['total' => '778.00', 'unrated' => 1, 'arr' => '9336.00', 'subscriptions' => 9])
            ->assertJsonPath('data.running', ['count' => 8, 'ending' => 1, 'paused' => 2])
            ->assertJsonPath('data.trials', ['count' => 1, 'begun' => 1, 'converted' => 1])
            // Made active in January: D, E, F, G and I - I after its trial - adding all but F's.
            ->assertJsonPath('data.activated', ['count' => 5, 'mrr' => '438.00'])
            // C cancelled, of the 7 active as January began - not O, a trial never made active.
            ->assertJsonPath('data.ended', ['count' => 1, 'active_at_start' => 7, 'rate' => '14.3', 'mrr' => '100.00'])
            // 5 Jan's D, E (108.00) and G; 10 Jan's A, C, J, K, M, P and I - I's missed on the 8th.
            ->assertJsonPath('data.invoiced', ['count' => 10, 'total' => '878.00', 'caught_up' => 1])
            ->json('data');

        // A Past Due since the day after its invoice of 10 Dec was due - C too, but cancelled since - and M suspended.
        $this->assertSame(['count' => 1, 'suspended' => 1, 'listed' => 2], array_diff_key($january['past_due'], ['subscriptions' => 0]));
        $this->assertSame([
            ['id' => $id['A'], 'number' => 'SUB-00001', 'customer' => 'Karim Rahman', 'past_due_on' => '2026-12-18', 'suspended' => false],
            ['id' => $id['M'], 'number' => 'SUB-00006', 'customer' => 'Nadia Islam', 'past_due_on' => '2027-01-02', 'suspended' => true],
        ], $january['past_due']['subscriptions']);

        // F's invoice failing - tried again on the 10th.
        $this->assertSame(1, $january['failed']['count']);
        $this->assertSame([$id['F'], 'SUB-00011/1', 'Karim Rahman', '2027-01-05', 2], array_values(array_intersect_key($january['failed']['periods'][0], array_flip(['subscription_id', 'reference', 'customer', 'bill_on', 'attempts']))));
        $this->assertStringStartsWith('There is no exchange rate for GBP on ', $january['failed']['periods'][0]['note']);

        // Terms ending in 30 days: A's renewing by itself, P's waiting to be confirmed.
        $this->assertSame(['count' => 2, 'subscriptions' => [
            ['id' => $id['A'], 'number' => 'SUB-00001', 'customer' => 'Karim Rahman', 'plan' => 'Gold', 'renews_on' => '2027-02-10', 'renewal' => 'automatic'],
            ['id' => $id['P'], 'number' => 'SUB-00007', 'customer' => 'Nadia Islam', 'plan' => 'Manual', 'renews_on' => '2027-02-10', 'renewal' => 'unconfirmed'],
        ]], $january['renewing']);

        $this->assertSame([
            ['name' => 'Gold', 'subscriptions' => 4, 'mrr' => '400.00'],
            ['name' => 'Weekly', 'subscriptions' => 1, 'mrr' => '130.00'],
            ['name' => 'Euro', 'subscriptions' => 1, 'mrr' => '108.00'],
            ['name' => 'Yearly', 'subscriptions' => 1, 'mrr' => '100.00'],
            ['name' => 'Manual', 'subscriptions' => 1, 'mrr' => '40.00'],
        ], $january['top_plans']);

        // December: the seven made active, O's and I's trials begun, none ended - no churn rate with none active as it began - and their invoices.
        $this->getJson(self::OVERVIEW.'?range=custom&date_from=2026-12-01&date_to=2026-12-31')->assertOk()
            ->assertJsonPath('data.from', '2026-12-01')
            ->assertJsonPath('data.mrr.total', '778.00')
            ->assertJsonPath('data.activated', ['count' => 7, 'mrr' => '640.00'])
            ->assertJsonPath('data.trials', ['count' => 1, 'begun' => 2, 'converted' => 0])
            ->assertJsonPath('data.ended', ['count' => 0, 'active_at_start' => 0, 'rate' => null, 'mrr' => '0.00'])
            ->assertJsonPath('data.invoiced', ['count' => 7, 'total' => '1740.00', 'caught_up' => 0]);

        $this->getJson(self::OVERVIEW.'?range=custom&date_from=2027-01-31&date_to=2027-01-01')->assertUnprocessable()->assertJsonValidationErrors(['date_to']);

        // One who may see subscriptions sees it; one who may not, not.
        Sanctum::actingAs($this->member(['dashboard.view', 'subscriptions.subscriptions.view']));
        $this->getJson(self::OVERVIEW)->assertOk()->assertJsonPath('data.mrr.total', '778.00');
        Sanctum::actingAs($this->member(['dashboard.view', 'sales.invoices.view']));
        $this->getJson(self::OVERVIEW)->assertForbidden();
    }

    public function test_the_dashboard_shows_subscriptions_over_its_range_without_the_lists_to_those_who_may_see_them(): void
    {
        $this->story();

        $card = $this->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonPath('data.subscriptions.mrr.total', '778.00')
            ->assertJsonPath('data.subscriptions.ended.rate', '14.3')
            ->assertJsonPath('data.subscriptions.invoiced.total', '878.00')
            ->assertJsonPath('data.subscriptions.past_due', ['count' => 1, 'suspended' => 1])
            ->assertJsonPath('data.subscriptions.failed', ['count' => 1])
            ->assertJsonPath('data.subscriptions.top_plans.2.name', 'Euro')
            ->json('data.subscriptions');

        $this->assertArrayNotHasKey('renewing', $card);
        $this->assertArrayNotHasKey('from', $card);
        $this->assertCount(3, $card['top_plans']);

        // At Dhaka: G's 100.00, its invoice and its plan's share apart.
        $this->getJson("/api/v1/dashboard?location_id={$this->dhaka->id}")->assertOk()
            ->assertJsonPath('data.subscriptions.mrr', ['total' => '678.00', 'unrated' => 1, 'arr' => '8136.00', 'subscriptions' => 8])
            ->assertJsonPath('data.subscriptions.invoiced', ['count' => 9, 'total' => '778.00', 'caught_up' => 1])
            ->assertJsonPath('data.subscriptions.top_plans.0', ['name' => 'Gold', 'subscriptions' => 3, 'mrr' => '300.00']);

        // December's range: its invoices; the MRR is now's.
        $this->getJson('/api/v1/dashboard?range=custom&date_from=2026-12-01&date_to=2026-12-31')->assertOk()
            ->assertJsonPath('data.subscriptions.invoiced.total', '1740.00')
            ->assertJsonPath('data.subscriptions.mrr.total', '778.00');

        // One who may not see subscriptions: no card.
        Sanctum::actingAs($this->member(['dashboard.view', 'sales.invoices.view']));
        $this->getJson('/api/v1/dashboard')->assertOk()->assertJsonPath('data.subscriptions', null);
    }
}
