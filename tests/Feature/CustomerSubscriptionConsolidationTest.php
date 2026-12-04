<?php

namespace Tests\Feature;

use App\Jobs\SendDocumentEmail;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\DocumentEmail;
use App\Models\User\Item;
use App\Models\User\Location;
use App\Models\User\SalesDocument;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use App\Services\Shared\BusinessCalendar;
use App\Support\Permissions;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 20 Phase C2: invoice consolidation (section 20.14) - while Settings →
 * Customer Subscriptions combines invoices, a customer's subscriptions billed
 * the same day, alike in all one invoice holds, on one invoice: each line
 * keeping its own period, each subscription its own discount, e-mailed and
 * told once; those unlike, made by hand, or with the setting off, each on
 * its own.
 */
class CustomerSubscriptionConsolidationTest extends TestCase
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

    private Location $chattogram;

    private Contact $karim;

    private Item $support;

    /** Gold: 2 support hours at $50.00 taking no discount and 5 seats at $10.00 each; its add-ons Onboarding once ($150.00) and Extra Support ($20.00 an hour). */
    private array $gold;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);

        $this->offerSalesLite();
        $subscriptions = Application::create(['app_key' => 'subscriptions', 'name' => 'Subscriptions', 'family_key' => 'subscriptions', 'edition' => 'full', 'category_id' => Application::sole()->category_id, 'sort_order' => 50, 'is_active' => true, 'status' => 'available']);
        $subscriptions->packages()->attach(Package::pluck('id'));

        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD', 'additional_currencies' => ['EUR']])->save();
        $this->business->package()->associate(Package::where('key', 'premium')->sole())->save();

        $this->dhaka      = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK']);
        $this->chattogram = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Chattogram', 'code' => 'CTG']);
        $this->karim      = $this->business->contacts()->create(['name' => 'Karim Rahman', 'role' => 'customer', 'email' => 'karim@example.test', 'customer_payment_terms' => 7]);
        $this->support    = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Support Hours', 'unit' => 'Hour', 'sale_price' => '50.00']);
        $seat             = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Cloud Seat', 'unit' => 'Seat', 'sale_price' => '10.00']);
        $onboarding       = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Onboarding', 'unit' => 'Session', 'sale_price' => '150.00']);

        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();

        $this->gold = $this->plan('GOLD', [
            'lines'  => [
                ['item_id' => $this->support->id, 'billing_model' => 'fixed', 'quantity' => '2', 'unit_price' => '50', 'discountable' => false],
                ['item_id' => $seat->id, 'billing_model' => 'per_unit', 'quantity' => '5', 'unit_price' => '10'],
            ],
            'addons' => [
                ['item_id' => $onboarding->id, 'billing_model' => 'one_time', 'quantity' => '1', 'unit_price' => '150'],
                ['item_id' => $this->support->id, 'description' => 'Extra Support', 'billing_model' => 'per_unit', 'quantity' => '1', 'unit_price' => '20'],
            ],
        ]);
    }

    private function plan(string $code, array $fields): array
    {
        return $this->postJson(self::PLANS, ['code' => $code, 'name' => ucfirst(strtolower($code)), 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active', ...$fields])
            ->assertCreated()->json('data');
    }

    private function today(): CarbonImmutable
    {
        return app(BusinessCalendar::class)->today($this->business);
    }

    /** Karim on Gold at Dhaka from today, active: 5 seats, issued automatically - as $fields say otherwise. */
    private function subscribe(array $fields = []): array
    {
        return $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => $this->karim->id, 'customer_plan_id' => $this->gold['id'], 'plan_version' => 1, 'location_id' => $this->dhaka->id,
            'start_date' => $this->today()->toDateString(), 'lines' => [['quantity' => null], ['quantity' => '5']], 'addons' => [],
            'invoice_method' => 'issue', 'status' => 'active', 'agreed' => true,
            ...$fields,
        ])->assertCreated()->json('data');
    }

    private function combine(bool $on = true): void
    {
        $this->putJson(self::SETTINGS, ['subscription_prefix' => 'SUB-', 'default_interval_count' => 1, 'default_interval_unit' => 'month', 'default_timing' => 'advance', 'consolidate_invoices' => $on])
            ->assertOk()->assertJsonPath('data.consolidate_invoices', $on);
    }

    /** The schedule's hourly run, as the scheduler runs it - no one signed in. */
    private function runSchedule(string $output): void
    {
        $this->app['auth']->forgetGuards();
        $this->artisan('customer-subscriptions:invoice')->expectsOutput($output)->assertSuccessful();
        Sanctum::actingAs($this->user);
    }

    private function periodOf(array $subscription, int $number = 1): CustomerSubscriptionPeriod
    {
        return CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $subscription['id'])->where('sequence', $number - 1)->sole();
    }

    private function member(array $permissions): User
    {
        $user = User::factory()->create();
        $role = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => Permissions::expand($permissions)]);
        $this->business->members()->create(['user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);

        return $user;
    }

    public function test_a_customers_subscriptions_billed_the_same_day_share_one_invoice(): void
    {
        $this->getJson(self::SETTINGS)->assertOk()->assertJsonPath('data.consolidate_invoices', false);
        $this->combine();

        $first   = $this->subscribe(['lines' => [['quantity' => null], ['quantity' => '8']], 'addons' => [['index' => 0], ['index' => 1, 'quantity' => '2']], 'discount_type' => 'percent', 'discount_value' => '10']);
        $second  = $this->subscribe();
        $there   = $this->subscribe(['location_id' => $this->chattogram->id]);
        $nadia   = $this->business->contacts()->create(['name' => 'Nadia Islam', 'role' => 'customer']);
        $another = $this->subscribe(['contact_id' => $nadia->id]);

        $this->runSchedule('Billed 4 periods.');

        $together = $this->periodOf($first)->invoice()->with('lines')->first();
        $this->assertSame($together->id, $this->periodOf($second)->sales_document_id);
        $this->assertSame(3, SalesDocument::query()->count());
        $this->assertNotSame($together->id, $this->periodOf($there)->sales_document_id);
        $this->assertNotSame($together->id, $this->periodOf($another)->sales_document_id);

        // Each subscription's lines in turn, each keeping its own period and discount: $358.00 and $150.00.
        $this->assertSame(['SUB-00001, SUB-00002', 'issued', '508.00'], [$together->sales_reference, $together->status->value, (string) $together->grand_total]);
        $this->assertSame([
            [$this->periodOf($first)->id, 'Support Hours', '0.00'], [$this->periodOf($first)->id, 'Cloud Seat', '8.00'], [$this->periodOf($first)->id, 'Onboarding', '0.00'], [$this->periodOf($first)->id, 'Support Hours', '4.00'],
            [$this->periodOf($second)->id, 'Support Hours', '0.00'], [$this->periodOf($second)->id, 'Cloud Seat', '0.00'],
        ], $together->lines->map(fn ($line) => [$line->customer_subscription_period_id, $line->name, $line->discount_amount])->all());
        $this->assertStringStartsWith('Made by Subscriptions for 2 billing periods, combined: SUB-00001/1: ', $together->internal_notes);
        $this->assertSame(1, ActivityLog::query()->where('description', 'like', "Issued invoice {$together->number} for subscriptions SUB-00001/1 (% and SUB-00002/1 (%")->whereNull('user_id')->count());

        // Each says what it shares its invoice with.
        $rows = collect($this->getJson(self::RECURRING)->assertOk()->json('data'))->keyBy(fn (array $row) => "{$row['subscription']['number']}/{$row['number']}");
        $this->assertSame([['SUB-00002/1'], ['SUB-00001/1'], [], []], [$rows['SUB-00001/1']['with'], $rows['SUB-00002/1']['with'], $rows['SUB-00003/1']['with'], $rows['SUB-00004/1']['with']]);
        $this->getJson(self::SUBSCRIPTIONS."/{$second['id']}/invoices")->assertOk()->assertJsonPath('data.0.with', ['SUB-00001/1']);

        // A month on, together again - the add-on once not billed again.
        $this->travelTo($this->today()->addMonthNoOverflow()->setTime(1, 0));
        $this->runSchedule('Billed 4 periods.');
        $next = $this->periodOf($first, 2)->invoice;
        $this->assertSame([$next->id, '358.00'], [$this->periodOf($second, 2)->sales_document_id, (string) $next->grand_total]);
    }

    public function test_only_what_one_invoice_can_hold_is_combined(): void
    {
        $this->combine();
        $ana = $this->member(['subscriptions.subscriptions.view']);

        $alike = [$this->subscribe(), $this->subscribe()];
        $apart = [
            $this->subscribe(['invoice_method' => 'draft']),
            $this->subscribe(['billing_address' => ['line1' => 'House 7', 'country' => 'BD']]),
            $this->subscribe(['customer_reference' => 'PO-9']),
            $this->subscribe(['payment_terms' => 30]),
            $this->subscribe(['salesperson_id' => $ana->id]),
        ];
        // Its customer's terms written as its own, the same 7 days: alike.
        $sameTerms = $this->subscribe(['payment_terms' => 7]);

        $this->runSchedule('Billed 8 periods.');

        $this->assertSame(6, SalesDocument::query()->count());
        $this->assertSame(1, collect([...$alike, $sameTerms])->map(fn (array $subscription) => $this->periodOf($subscription)->sales_document_id)->unique()->count());
        foreach ($apart as $subscription) {
            $this->assertSame(1, CustomerSubscriptionPeriod::query()->where('sales_document_id', $this->periodOf($subscription)->sales_document_id)->count());
        }
    }

    public function test_a_combined_invoice_goes_out_once(): void
    {
        Queue::fake();
        $this->combine();

        $one = $this->subscribe(['invoice_method' => 'issue_email']);
        $two = $this->subscribe(['invoice_method' => 'issue_email']);
        $this->runSchedule('Billed 2 periods.');

        $invoice = $this->periodOf($one)->invoice;
        $this->assertSame($invoice->id, $this->periodOf($two)->sales_document_id);
        $this->assertSame(['karim@example.test', $invoice->id], [DocumentEmail::query()->sole()->to, (int) DocumentEmail::query()->sole()->emailable_id]);
        Queue::assertPushed(SendDocumentEmail::class, 1);
        $this->assertSame(['emailed', 'emailed'], [$this->periodOf($one)->sent_as, $this->periodOf($two)->sent_as]);
    }

    public function test_missed_periods_combine_by_their_billing_day(): void
    {
        $this->combine();
        $weekly = $this->plan('WEEKLY', ['interval_unit' => 'week', 'lines' => [['item_id' => $this->support->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '30']]]);
        $fields = ['customer_plan_id' => $weekly['id'], 'lines' => [['quantity' => null]], 'start_date' => $this->today()->subDays(20)->toDateString()];

        $subscriptions = [$this->subscribe($fields), $this->subscribe($fields)];
        CustomerSubscription::query()->update(['activated_at' => now()->subDays(20)]);

        // Three weeks' days passed unbilled: one invoice for each of them, both subscriptions on it, each missed.
        $this->runSchedule('Billed 6 periods.');
        $this->assertSame(3, SalesDocument::query()->count());

        foreach ([1, 2, 3] as $number) {
            [$one, $two] = [$this->periodOf($subscriptions[0], $number), $this->periodOf($subscriptions[1], $number)];
            $this->assertSame([$one->sales_document_id, true, true], [$two->sales_document_id, $one->late, $two->late]);
        }

        $this->assertTrue(ActivityLog::query()->where('description', 'like', 'Issued invoice % for subscriptions SUB-00001/1 (% and SUB-00002/1 (%) - their day was missed')->exists());
    }

    public function test_a_combined_invoice_that_fails_is_tried_again_combined(): void
    {
        $this->combine();
        $euro = $this->plan('EURO', ['currency' => 'EUR', 'lines' => [['item_id' => $this->support->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '40']]]);
        $fields = ['customer_plan_id' => $euro['id'], 'lines' => [['quantity' => null]]];

        $one = $this->subscribe($fields);
        $two = $this->subscribe($fields);

        // No rate for euros: each period kept failed, with why - and not tried again alone in the same run.
        $this->runSchedule('Billed 0 periods.');
        $this->assertSame(0, SalesDocument::query()->count());
        $this->assertSame([['failed', 1], ['failed', 1]], [[$this->periodOf($one)->status, $this->periodOf($one)->attempts], [$this->periodOf($two)->status, $this->periodOf($two)->attempts]]);
        $this->assertStringStartsWith('There is no exchange rate for EUR on ', $this->periodOf($one)->note);

        $this->runSchedule('Billed 0 periods.');
        $this->assertSame(2, $this->periodOf($two)->attempts);

        // Its rate added: made together.
        $this->business->exchangeRates()->create(['currency' => 'EUR', 'base_currency' => 'USD', 'rate' => '1.08', 'effective_date' => '2026-01-01']);
        $this->runSchedule('Billed 2 periods.');
        $invoice = $this->periodOf($one)->invoice;
        $this->assertSame([$invoice->id, 'EUR', '80.00'], [$this->periodOf($two)->sales_document_id, $invoice->currency, (string) $invoice->grand_total]);
    }

    public function test_off_by_hand_or_usage_alone_each_has_its_own(): void
    {
        // Off: each on its own.
        $one = $this->subscribe();
        $two = $this->subscribe();
        $this->runSchedule('Billed 2 periods.');
        $this->assertNotSame($this->periodOf($one)->sales_document_id, $this->periodOf($two)->sales_document_id);

        // By hand: on its own, the setting on.
        $this->combine();
        $this->postJson(self::SUBSCRIPTIONS."/{$one['id']}/invoice-now")->assertCreated()->assertJsonPath('data.with', []);
        $this->assertSame(1, CustomerSubscriptionPeriod::query()->where('sales_document_id', $this->periodOf($one, 2)->sales_document_id)->count());

        // A combined invoice voided: each of its periods invoiced again on its own.
        $three = $this->subscribe();
        $four  = $this->subscribe();
        $this->runSchedule('Billed 2 periods.');
        $together = $this->periodOf($three)->sales_document_id;
        $this->assertSame($together, $this->periodOf($four)->sales_document_id);
        $this->postJson("/api/v1/sales/invoices/{$together}/void", ['reason' => 'Billed twice'])->assertOk();
        $this->postJson(self::RECURRING."/{$this->periodOf($three)->id}/invoice-again")->assertCreated()->assertJsonPath('data.with', []);
        $this->assertNotSame($together, $this->periodOf($three)->sales_document_id);
        $this->assertSame($together, $this->periodOf($four)->sales_document_id);
        // The void one bills SUB-00004/1 alone now: SUB-00003/1 has its own.
        $this->getJson(self::RECURRING.'?status=void')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.subscription.number', 'SUB-00004')->assertJsonPath('data.0.with', []);

        // Usage alone, alike in all else: nothing on the invoice for it - Nothing to Bill - the other billed.
        $metric = $this->postJson('/api/v1/subscriptions/usage-metrics', ['code' => 'CALLS', 'name' => 'API Calls', 'unit' => 'call'])->assertCreated()->json('data');
        $usage  = $this->plan('USAGE', ['lines' => [['item_id' => $this->support->id, 'billing_model' => 'metered', 'usage_metric_id' => $metric['id'], 'included_quantity' => '0', 'unit_price' => '1']]]);
        $metered = $this->subscribe(['customer_plan_id' => $usage['id'], 'lines' => [['quantity' => null]], 'start_date' => $this->today()->toDateString()]);
        $billed  = $this->subscribe(['start_date' => $this->today()->toDateString()]);
        $this->runSchedule('Billed 2 periods.');
        $this->assertSame(['nothing', null], [$this->periodOf($metered)->status, $this->periodOf($metered)->sales_document_id]);
        $this->assertSame(1, CustomerSubscriptionPeriod::query()->where('sales_document_id', $this->periodOf($billed)->sales_document_id)->count());
    }
}
