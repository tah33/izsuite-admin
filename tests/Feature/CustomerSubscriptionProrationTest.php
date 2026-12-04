<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\Item;
use App\Models\User\Location;
use App\Models\User\SalesDocument;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Services\Shared\BusinessCalendar;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 20 Phase D2a: proration (section 20.17) of a subscription that starts
 * partway through a billing period:
 *
 * - a plan's proration policy, from Settings → Customer Subscriptions and
 *   kept in its versions;
 * - its partial days, to its anchor, prorated by days on its first period's
 *   invoice, or on an invoice of their own, charged at once - its first
 *   invoice, with its one-time charges;
 * - or not billed, under no proration or the next renewal;
 * - from a trial's end;
 * - a partial days' invoice failed, tried again, invoiced again once voided,
 *   and combined with another subscription's.
 */
class CustomerSubscriptionProrationTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const SUBSCRIPTIONS = '/api/v1/subscriptions/subscriptions';

    private const RECURRING = '/api/v1/subscriptions/recurring-invoices';

    private const PLANS = '/api/v1/subscriptions/plans';

    private const SETTINGS = '/api/v1/business-settings/subscriptions';

    private User $user;

    private Workspace $business;

    private Location $dhaka;

    private Contact $karim;

    private Item $support;

    private Item $seat;

    private Item $onboarding;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);

        $this->offerSalesLite();
        $subscriptions = Application::create(['app_key' => 'subscriptions', 'name' => 'Subscriptions', 'family_key' => 'subscriptions', 'edition' => 'full', 'category_id' => Application::sole()->category_id, 'sort_order' => 50, 'is_active' => true, 'status' => 'available']);
        $subscriptions->packages()->attach(Package::pluck('id'));

        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD', 'additional_currencies' => ['EUR'], 'date_format' => 'd M Y'])->save();
        $this->business->package()->associate(Package::where('key', 'premium')->sole())->save();

        $this->dhaka      = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK']);
        $this->karim      = $this->business->contacts()->create(['name' => 'Karim Rahman', 'role' => 'customer', 'email' => 'karim@example.test', 'customer_payment_terms' => 7]);
        $this->support    = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Support Hours', 'unit' => 'Hour', 'sale_price' => '50.00']);
        $this->seat       = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Cloud Seat', 'unit' => 'Seat', 'sale_price' => '10.00']);
        $this->onboarding = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Onboarding', 'unit' => 'Session', 'sale_price' => '150.00']);

        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();

        // 20 Jan 2027: the days to 1 Feb are 12 of January's 31.
        $this->travelTo(CarbonImmutable::parse('2027-01-20 09:00', app(BusinessCalendar::class)->timezone($this->business)));
    }

    /** Prorated: 2 support hours at $50.00 and seats at $10.00 monthly in advance, a $75.00 setup fee, its partial days on its first invoice - as $fields say otherwise. */
    private function plan(array $fields = []): array
    {
        // A field given as null is left out.
        return $this->postJson(self::PLANS, array_filter([
            'code' => 'PRO', 'name' => 'Prorated', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active',
            'proration' => 'next_invoice',
            'lines'     => [
                ['item_id' => $this->support->id, 'billing_model' => 'fixed', 'quantity' => '2', 'unit_price' => '50'],
                ['item_id' => $this->seat->id, 'billing_model' => 'per_unit', 'quantity' => '5', 'unit_price' => '10'],
                ['item_id' => $this->onboarding->id, 'billing_model' => 'one_time', 'charge_kind' => 'setup', 'quantity' => '1', 'unit_price' => '75'],
            ],
            ...$fields,
        ], fn ($value) => $value !== null))->assertCreated()->json('data');
    }

    private function today(): CarbonImmutable
    {
        return app(BusinessCalendar::class)->today($this->business);
    }

    /** Karim on $plan at Dhaka from today, anchored on 1 Feb 2027, 8 seats, activated at once and issued automatically - as $fields say otherwise. */
    private function subscribe(array $plan, array $fields = []): array
    {
        return $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => $this->karim->id, 'customer_plan_id' => $plan['id'], 'plan_version' => $plan['version'], 'location_id' => $this->dhaka->id,
            'start_date' => $this->today()->toDateString(), 'anchor_date' => '2027-02-01',
            'lines' => [['quantity' => null], ['quantity' => '8'], ['quantity' => null]], 'addons' => [],
            'invoice_method' => 'issue', 'status' => 'active', 'agreed' => true,
            ...$fields,
        ])->assertCreated()->json('data');
    }

    /** The schedule's hourly run, as the scheduler runs it - no one signed in. */
    private function runSchedule(string $output): void
    {
        $this->app['auth']->forgetGuards();
        $this->artisan('customer-subscriptions:invoice')->expectsOutput($output)->assertSuccessful();
        Sanctum::actingAs($this->user);
    }

    /** Its period $number's row (from 1) - its partial days' when none. */
    private function period(array $subscription, ?int $number): ?CustomerSubscriptionPeriod
    {
        return CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $subscription['id'])
            ->when($number === null, fn ($query) => $query->where('kind', CustomerSubscriptionPeriod::PARTIAL), fn ($query) => $query->where('kind', 'period')->where('sequence', $number - 1))
            ->first();
    }

    private function invoiceOf(array $subscription, ?int $number): ?SalesDocument
    {
        return $this->period($subscription, $number)?->invoice()->with('lines')->first();
    }

    /** Each of its lines: [name, quantity, unit price, discount]. */
    private function linesOf(SalesDocument $invoice): array
    {
        $money = fn ($amount) => number_format((float) $amount, 2, '.', '');

        return $invoice->lines->map(fn ($line) => [$line->name, (string) (float) $line->quantity, $money($line->unit_price), $line->discount_value === null ? null : $money($line->discount_value)])->all();
    }

    public function test_a_plan_takes_its_proration_policy_from_the_settings_and_keeps_it_in_its_versions(): void
    {
        // Settings → Customer Subscriptions: a new plan's, its partial days on its next invoice to start with.
        $settings = ['subscription_prefix' => 'SUB-', 'default_interval_count' => 1, 'default_interval_unit' => 'month', 'default_timing' => 'advance'];
        $this->getJson(self::SETTINGS)->assertOk()->assertJsonPath('data.default_proration', 'next_invoice');
        $this->getJson(self::PLANS.'/defaults')->assertOk()->assertJsonPath('data.proration', 'next_invoice');
        $this->putJson(self::SETTINGS, [...$settings, 'default_proration' => 'immediate'])->assertOk()->assertJsonPath('data.default_proration', 'immediate');
        $this->putJson(self::SETTINGS, [...$settings, 'default_proration' => 'sometimes'])->assertUnprocessable()->assertJsonValidationErrors(['default_proration']);
        $this->getJson(self::PLANS.'/defaults')->assertOk()->assertJsonPath('data.proration', 'immediate');

        // A plan given none takes the settings'; one given its own keeps it.
        $plan = $this->plan(['proration' => null]);
        $this->assertSame('immediate', $plan['proration']);
        $this->assertSame('none', $this->plan(['code' => 'NONE', 'proration' => 'none'])['proration']);
        $this->postJson(self::PLANS, ['code' => 'BAD', 'name' => 'Bad', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'proration' => 'later',
            'lines' => [['item_id' => $this->seat->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '10']]])->assertUnprocessable()->assertJsonValidationErrors(['proration']);

        // Kept in its versions with its other terms: saved as it is, no new version; changed, the next - a plan changed without it keeps its own.
        $form = fn (array $changes = []) => [
            ...collect($plan)->only(['code', 'name', 'currency', 'interval_count', 'interval_unit', 'timing', 'proration'])->all(),
            'lines' => array_map(fn (array $line) => collect($line)->only(['id', 'item_id', 'description', 'billing_model', 'charge_kind', 'quantity', 'unit_price'])->all(), $plan['lines']),
            ...$changes,
        ];
        $this->putJson(self::PLANS."/{$plan['id']}", $form())->assertOk()->assertJsonPath('data.version', 1);
        $this->putJson(self::PLANS."/{$plan['id']}", collect($form())->except('proration')->all())->assertOk()->assertJsonPath('data.version', 1)->assertJsonPath('data.proration', 'immediate');
        $this->putJson(self::PLANS."/{$plan['id']}", $form(['proration' => 'next_renewal']))->assertOk()->assertJsonPath('data.version', 2);
        $this->getJson(self::PLANS."/{$plan['id']}/versions/1")->assertOk()->assertJsonPath('data.proration', 'immediate');
        $this->getJson(self::PLANS."/{$plan['id']}/versions/2")->assertOk()->assertJsonPath('data.proration', 'next_renewal');

        // A subscription takes its version's.
        $sub = $this->subscribe($this->getJson(self::PLANS."/{$plan['id']}")->json('data'), ['status' => 'draft']);
        $this->assertSame('next_renewal', $sub['proration']);
    }

    public function test_partial_days_are_prorated_on_its_first_periods_invoice(): void
    {
        $plan = $this->plan();

        // 12 of January's 31 days of $180.00: $69.68 - its 10% discount off that too ($6.97).
        $sub = $this->subscribe($plan, ['discount_type' => 'percent', 'discount_value' => '10']);
        $this->assertSame(['next_invoice', '162.00', null, null], [$sub['proration'], $sub['amount'], $sub['schedule']['unbilled_from'], $sub['schedule']['unbilled_until']]);
        $this->assertSame(['starts_on' => '2027-01-20', 'ends_on' => '2027-01-31', 'days' => 12, 'of_days' => 31, 'bill_on' => '2027-02-01', 'amount' => '62.71'], $sub['schedule']['partial']);
        $this->assertSame(['2027-02-01', '2027-02-01'], [$sub['schedule']['first_invoice_date'], $sub['schedule']['next_invoice_date']]);

        // Nothing is billed before its anchor.
        $this->runSchedule('Billed 0 periods.');

        // On its anchor: its first period, its setup fee, and its partial days - a line of their own each, saying their days.
        $this->travelTo(CarbonImmutable::parse('2027-02-01 09:00', app(BusinessCalendar::class)->timezone($this->business)));
        $this->runSchedule('Billed 1 period.');
        $invoice = $this->invoiceOf($sub, 1);
        $this->assertSame([
            ['Support Hours', '2', '50.00', '10.00'],
            ['Cloud Seat', '8', '10.00', '8.00'],
            ['Onboarding', '1', '75.00', null],
            ['Support Hours', '1', '38.71', '3.87'],
            ['Cloud Seat', '1', '30.97', '3.10'],
        ], $this->linesOf($invoice));
        $this->assertSame("12 of 31 days of USD 100.00 monthly\nSUB-00001: prorated, 20 Jan 2027 to 31 Jan 2027", $invoice->lines[3]->description);
        $this->assertSame("12 of 31 days of 8 at USD 10.00, USD 80.00 monthly\nSUB-00001: prorated, 20 Jan 2027 to 31 Jan 2027", $invoice->lines[4]->description);
        $this->assertSame([null, null], [$invoice->lines[3]->unit, $invoice->lines[4]->unit]);
        $this->assertSame('299.71', (string) $invoice->grand_total);
        $this->assertNull($this->period($sub, null));

        // The next period is billed in full, no more.
        $this->travelTo(CarbonImmutable::parse('2027-03-01 09:00', app(BusinessCalendar::class)->timezone($this->business)));
        $this->runSchedule('Billed 1 period.');
        $this->assertSame([['Support Hours', '2', '50.00', '10.00'], ['Cloud Seat', '8', '10.00', '8.00']], $this->linesOf($this->invoiceOf($sub, 2)));

        // An amount off each period is prorated alike: $20.00 for 12 of 31 days is $7.74.
        $this->travelTo(CarbonImmutable::parse('2027-01-20 09:00', app(BusinessCalendar::class)->timezone($this->business)));
        $off = $this->subscribe($plan, ['discount_type' => 'amount', 'discount_value' => '20', 'status' => 'draft']);
        $this->assertSame('61.94', $off['schedule']['partial']['amount']);

        // In arrears, they come with its first period's invoice, as it is over.
        $later = $this->subscribe($this->plan(['code' => 'LATER', 'timing' => 'arrears']), ['status' => 'draft']);
        $this->assertSame(['2027-03-01', '69.68'], [$later['schedule']['partial']['bill_on'], $later['schedule']['partial']['amount']]);
    }

    public function test_partial_days_charged_at_once_are_its_first_invoice_with_its_one_time_charges(): void
    {
        $plan = $this->plan(['proration' => 'immediate']);
        $sub  = $this->subscribe($plan, ['discount_type' => 'amount', 'discount_value' => '20']);

        // Due on their first day: today.
        $this->assertSame(['2027-01-20', '2027-01-20', '61.94'], [$sub['schedule']['first_invoice_date'], $sub['schedule']['next_invoice_date'], $sub['schedule']['partial']['amount']]);

        $this->runSchedule('Billed 1 period.');
        $partial = $this->period($sub, null);
        $this->assertSame(['partial', null, 'Partial', '2027-01-20', '2027-01-31', '2027-01-20', false], [$partial->kind, $partial->sequence, $partial->label(), $partial->starts_on->toDateString(), $partial->ends_on->toDateString(), $partial->bill_on->toDateString(), $partial->late]);
        $invoice = $partial->invoice()->with('lines')->first();
        $this->assertSame([['Onboarding', '1', '75.00', null], ['Support Hours', '1', '38.71', '4.30'], ['Cloud Seat', '1', '30.97', '3.44']], $this->linesOf($invoice));
        $this->assertSame('136.94', (string) $invoice->grand_total);
        $this->assertSame('SUB-00001', $invoice->sales_reference);
        $this->assertStringContainsString("SUB-00001's days before its billing anchor (SUB-00001/Partial), prorated: 20 Jan 2027 to 31 Jan 2027.", $invoice->internal_notes);
        $this->assertTrue(ActivityLog::query()->where('description', "Issued invoice {$invoice->number} for subscription SUB-00001/Partial (20 Jan 2027 to 31 Jan 2027)")->exists());
        $this->assertSame('2027-02-01', CustomerSubscription::find($sub['id'])->next_invoice_date->toDateString());

        // Shown among its invoices, numbered none.
        $this->getJson(self::SUBSCRIPTIONS."/{$sub['id']}/invoices")->assertOk()->assertJsonPath('data.0.kind', 'partial')->assertJsonPath('data.0.number', null);

        // Its first period: in full, its setup fee charged already.
        $this->travelTo(CarbonImmutable::parse('2027-02-01 09:00', app(BusinessCalendar::class)->timezone($this->business)));
        $this->runSchedule('Billed 1 period.');
        $this->assertSame([['Support Hours', '2', '50.00', '11.11'], ['Cloud Seat', '8', '10.00', '8.89']], $this->linesOf($this->invoiceOf($sub, 1)));
        $this->getJson(self::SUBSCRIPTIONS."/{$sub['id']}/invoices")->assertOk()->assertJsonPath('data.*.kind', ['period', 'partial']);

        // Voided, it is invoiced again the same way.
        $this->postJson("/api/v1/sales/invoices/{$invoice->id}/void", ['reason' => 'Wrong seats'])->assertOk();
        $again = $this->postJson(self::RECURRING."/{$partial->id}/invoice-again")->assertCreated()->json('data');
        $this->assertNotSame($invoice->id, $again['invoice']['id']);
        $this->assertSame([['Onboarding', '1', '75.00', null], ['Support Hours', '1', '38.71', '4.30'], ['Cloud Seat', '1', '30.97', '3.44']], $this->linesOf(SalesDocument::with('lines')->find($again['invoice']['id'])));
    }

    public function test_partial_days_are_not_billed_under_no_proration_or_the_next_renewal(): void
    {
        foreach (['none' => 'NONE', 'next_renewal' => 'RENEW'] as $policy => $code) {
            $sub = $this->subscribe($this->plan(['code' => $code, 'proration' => $policy]));

            $this->assertSame(['2027-01-20', '2027-01-31', null, '2027-02-01'], [$sub['schedule']['unbilled_from'], $sub['schedule']['unbilled_until'], $sub['schedule']['partial'], $sub['schedule']['next_invoice_date']], $policy);
        }

        $this->runSchedule('Billed 0 periods.');
        $this->travelTo(CarbonImmutable::parse('2027-02-01 09:00', app(BusinessCalendar::class)->timezone($this->business)));
        $this->runSchedule('Billed 2 periods.');

        foreach (CustomerSubscription::all() as $sub) {
            $this->assertSame([['Support Hours', '2', '50.00', null], ['Cloud Seat', '8', '10.00', null], ['Onboarding', '1', '75.00', null]], $this->linesOf($this->invoiceOf(['id' => $sub->id], 1)));
        }

        // Anchored on its start, nothing is partial, whatever its policy.
        $this->assertNull($this->subscribe($this->plan(['code' => 'START', 'proration' => 'immediate']), ['anchor_date' => null, 'status' => 'draft'])['schedule']['partial']);
    }

    public function test_partial_days_run_from_a_trials_end(): void
    {
        // A 7-day trial to 27 Jan, anchored on 1 Feb: 5 of January's 31 days, charged at once as it is made active.
        $plan = $this->plan(['proration' => 'immediate', 'trial_days' => 7]);
        $sub  = $this->subscribe($plan, ['trial_end_date' => '2027-01-27']);
        $this->assertSame(['trialing', '2027-01-27', '2027-01-27', '2027-01-31', 5, '29.03'], [$sub['status'], $sub['schedule']['next_invoice_date'], $sub['schedule']['partial']['starts_on'], $sub['schedule']['partial']['ends_on'], $sub['schedule']['partial']['days'], $sub['schedule']['partial']['amount']]);

        // As its trial ends, made active and its partial days billed the same run - its first invoice, with its setup fee.
        $this->travelTo(CarbonImmutable::parse('2027-01-27 09:00', app(BusinessCalendar::class)->timezone($this->business)));
        $this->runSchedule('Billed 1 period.');
        $this->assertSame([['Onboarding', '1', '75.00', null], ['Support Hours', '1', '16.13', null], ['Cloud Seat', '1', '12.90', null]], $this->linesOf($this->invoiceOf($sub, null)));
        $this->assertSame(['active', '2027-02-01'], [CustomerSubscription::find($sub['id'])->status, CustomerSubscription::find($sub['id'])->next_invoice_date->toDateString()]);

        // Made active by hand before its trial ends, its anchor kept: billed from today.
        $this->travelTo(CarbonImmutable::parse('2027-01-20 09:00', app(BusinessCalendar::class)->timezone($this->business)));
        $early = $this->subscribe($plan, ['trial_end_date' => '2027-01-27']);
        $made  = $this->postJson(self::SUBSCRIPTIONS."/{$early['id']}/convert", ['agreed' => true])->assertOk()->json('data');
        $this->assertSame(['2027-01-20', '2027-02-01', '2027-01-20', '2027-01-20', 12], [$made['trial_end_date'], $made['anchor_date'], $made['schedule']['next_invoice_date'], $made['schedule']['partial']['starts_on'], $made['schedule']['partial']['days']]);
    }

    public function test_a_partial_days_invoice_that_fails_is_tried_again_and_combined_with_another(): void
    {
        // In euros, with no rate for them yet: their invoice cannot be made.
        $plan = $this->plan(['code' => 'EURO', 'currency' => 'EUR', 'proration' => 'immediate']);
        $sub  = $this->subscribe($plan);

        $this->runSchedule('Billed 0 periods.');
        $failed = $this->period($sub, null);
        $this->assertSame(['failed', 1], [$failed->status, $failed->attempts]);
        $this->assertStringStartsWith('There is no exchange rate for EUR on 20 Jan 2027.', $failed->note);
        $this->assertTrue(ActivityLog::query()->where('description', 'like', 'Could not make the invoice for subscription SUB-00001/Partial: There is no exchange rate for EUR%')->exists());

        // With a rate, the next run bills them.
        $this->business->exchangeRates()->create(['currency' => 'EUR', 'base_currency' => 'USD', 'rate' => '1.10', 'effective_date' => '2027-01-01']);
        $this->runSchedule('Billed 1 period.');
        $this->assertSame(['invoiced', 2], [$this->period($sub, null)->status, $this->period($sub, null)->attempts]);
        $this->assertSame('EUR', $this->invoiceOf($sub, null)->currency);

        // Combined: two of Karim's subscriptions' partial days, due the same day, on one invoice.
        $settings = ['subscription_prefix' => 'SUB-', 'default_interval_count' => 1, 'default_interval_unit' => 'month', 'default_timing' => 'advance', 'consolidate_invoices' => true];
        $this->putJson(self::SETTINGS, $settings)->assertOk();
        $usd = $this->plan(['code' => 'ONCE', 'proration' => 'immediate']);
        $one = $this->subscribe($usd);
        $two = $this->subscribe($usd, ['lines' => [['quantity' => null], ['quantity' => '2'], ['quantity' => null]]]);

        $this->runSchedule('Billed 2 periods.');
        $invoice = $this->invoiceOf($one, null);
        $this->assertSame($invoice->id, $this->invoiceOf($two, null)->id);
        $this->assertSame('SUB-00002, SUB-00003', $invoice->sales_reference);
        $this->assertCount(6, $invoice->lines);
        $this->assertSame(['2027-02-01', '2027-02-01'], [CustomerSubscription::find($one['id'])->next_invoice_date->toDateString(), CustomerSubscription::find($two['id'])->next_invoice_date->toDateString()]);
    }
}
