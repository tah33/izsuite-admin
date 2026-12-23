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
use App\Support\FeatureCatalog;
use App\Support\Permissions;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\HoldsFeaturesBack;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 20 Phase C1: recurring invoices (sections 20.12 and 20.13) - each
 * active subscription's billing periods invoiced on schedule, once each,
 * through the business's Sales invoices: a draft for review, issued, or
 * issued and e-mailed; its lines and add-ons, a tiered line in its portions,
 * its one-time add-ons on its first, its discount shared over what takes it,
 * the tax of the day; missed periods caught up; a failure kept and tried
 * again; made by hand under Generate Invoices; the Recurring Invoices page.
 */
class CustomerSubscriptionInvoicesTest extends TestCase
{
    use HoldsFeaturesBack;
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const SUBSCRIPTIONS = '/api/v1/subscriptions/subscriptions';

    private const RECURRING = '/api/v1/subscriptions/recurring-invoices';

    private const PLANS = '/api/v1/subscriptions/plans';

    private User $user;

    private Workspace $business;

    private Location $dhaka;

    private Location $chattogram;

    private Contact $karim;

    private Item $support;

    private Item $seat;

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
        $this->seat       = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Cloud Seat', 'unit' => 'Seat', 'sale_price' => '10.00']);
        $onboarding       = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Onboarding', 'unit' => 'Session', 'sale_price' => '150.00']);

        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();

        $this->gold = $this->plan('GOLD', [
            'lines'  => [
                ['item_id' => $this->support->id, 'billing_model' => 'fixed', 'quantity' => '2', 'unit_price' => '50', 'discountable' => false],
                ['item_id' => $this->seat->id, 'billing_model' => 'per_unit', 'quantity' => '5', 'unit_price' => '10'],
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

    /** Karim on Gold at Dhaka from today, active: 8 seats, both add-ons (2 hours of Extra Support), 10% off, issued automatically - as $fields say otherwise. */
    private function subscribe(array $fields = []): array
    {
        return $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => $this->karim->id, 'customer_plan_id' => $this->gold['id'], 'plan_version' => 1, 'location_id' => $this->dhaka->id,
            'start_date' => $this->today()->toDateString(),
            'lines'      => [['quantity' => null], ['quantity' => '8']],
            'addons'     => [['index' => 0], ['index' => 1, 'quantity' => '2']],
            'invoice_method' => 'issue', 'customer_reference' => 'PO-7', 'discount_type' => 'percent', 'discount_value' => '10',
            'status' => 'active', 'agreed' => true,
            ...$fields,
        ])->assertCreated()->json('data');
    }

    /** The schedule's hourly run, as the scheduler runs it - no one signed in - then signed in again as $as. */
    private function runSchedule(string $output, ?User $as = null): void
    {
        $this->app['auth']->forgetGuards();
        $this->artisan('customer-subscriptions:invoice')->expectsOutput($output)->assertSuccessful();
        Sanctum::actingAs($as ?? $this->user);
    }

    private function member(array $permissions, ?array $locations = null): User
    {
        $user   = User::factory()->create();
        $role   = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => Permissions::expand($permissions)]);
        $member = $this->business->members()->create([
            'user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id,
            'location_access' => $locations === null ? WorkspaceMember::ALL_LOCATIONS : WorkspaceMember::SELECTED_LOCATIONS,
        ]);
        $member->locations()->sync($locations ?? []);

        return $user;
    }

    private function invoiceOf(array $subscription, int $number): ?SalesDocument
    {
        return CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $subscription['id'])->where('sequence', $number - 1)->first()?->invoice()->with('lines')->first();
    }

    private function invoicesOf(array $subscription): TestResponse
    {
        return $this->getJson(self::SUBSCRIPTIONS."/{$subscription['id']}/invoices")->assertOk();
    }

    public function test_the_schedule_invoices_each_period_once_as_its_subscription_says(): void
    {
        $ana          = $this->member(['subscriptions.subscriptions.view']);
        $subscription = $this->subscribe(['salesperson_id' => $ana->id, 'billing_address' => ['line1' => 'Level 4', 'city' => 'Dhaka', 'country' => 'BD']]);
        $today        = $this->today();
        $this->assertSame($today->toDateString(), $subscription['schedule']['next_invoice_date']);

        $this->runSchedule('Billed 1 period.');
        // Run again, nothing more is made.
        $this->runSchedule('Billed 0 periods.');

        $invoice = $this->invoiceOf($subscription, 1);
        $this->assertSame('issued', $invoice->status->value);
        $this->assertNotNull($invoice->number);
        $this->assertSame([$today->toDateString(), $today->addDays(7)->toDateString(), 7], [substr((string) $invoice->document_date, 0, 10), substr((string) $invoice->due_date, 0, 10), $invoice->payment_terms]);
        $this->assertSame(['USD', '1.00000000', 'SUB-00001', 'PO-7', $ana->id, $this->dhaka->id, $this->karim->id], [$invoice->currency, (string) $invoice->exchange_rate, $invoice->sales_reference, $invoice->customer_reference, $invoice->salesperson_id, $invoice->location_id, $invoice->contact_id]);
        $this->assertSame('Level 4', $invoice->billing_address['line1']);
        $this->assertSame('subscriptions', $invoice->sourceApp->family_key);
        // Support taking no discount, 8 seats and 2 hours of Extra Support taking $12.00 between them, and Onboarding once: $358.00.
        $this->assertSame([
            ['Support Hours', '2.000', '50.00', '0.00'], ['Cloud Seat', '8.000', '10.00', '8.00'], ['Onboarding', '1.000', '150.00', '0.00'], ['Support Hours', '2.000', '20.00', '4.00'],
        ], $invoice->lines->map(fn ($line) => [$line->name, $line->quantity, $line->unit_price, $line->discount_amount])->all());
        $this->assertSame('358.00', (string) $invoice->grand_total);
        $this->assertSame('358.00', (string) $invoice->balance_due);
        $this->assertStringStartsWith("Extra Support\nSUB-00001/1: ", $invoice->lines[3]->description);
        $this->assertSame('SUB-00001: once', $invoice->lines[2]->description);
        $period = CustomerSubscriptionPeriod::query()->sole();
        $this->assertSame([$period->id], $invoice->lines->pluck('customer_subscription_period_id')->unique()->values()->all());
        $this->assertSame([0, 'invoiced', 'issued', false, 1, null], [$period->sequence, $period->status, $period->sent_as, $period->late, $period->attempts, $period->made_by]);
        $this->assertTrue(ActivityLog::query()->where('description', 'like', "Issued invoice {$invoice->number} for subscription SUB-00001/1 (%")->whereNull('user_id')->exists());

        // Its next period, a month on: its add-on once is not billed again.
        $next = $today->addMonthNoOverflow();
        $this->getJson(self::SUBSCRIPTIONS."/{$subscription['id']}")->assertJsonPath('data.schedule.next_invoice_date', $next->toDateString());
        $this->travelTo($next->setTime(1, 0));
        $this->runSchedule('Billed 1 period.');
        $second = $this->invoiceOf($subscription, 2);
        $this->assertSame(['Support Hours', 'Cloud Seat', 'Support Hours'], $second->lines->pluck('name')->all());
        $this->assertSame('208.00', (string) $second->grand_total);

        $this->invoicesOf($subscription)->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.number', 2)
            ->assertJsonPath('data.0.starts_on', $next->toDateString())
            ->assertJsonPath('data.0.invoice.number', $second->number)
            ->assertJsonPath('data.0.invoice.grand_total', '208.00')
            ->assertJsonPath('data.1.made_by', null);
    }

    public function test_how_its_invoices_go_out(): void
    {
        Queue::fake();

        $draft  = $this->subscribe(['invoice_method' => 'draft']);
        $emails = $this->subscribe(['invoice_method' => 'issue_email', 'discount_type' => null]);
        $nadia  = $this->business->contacts()->create(['name' => 'Nadia Islam', 'role' => 'customer']);
        $silent = $this->subscribe(['invoice_method' => 'issue_email', 'contact_id' => $nadia->id]);

        $this->runSchedule('Billed 3 periods.');

        // A draft for review: no number, no sale yet.
        $review = $this->invoiceOf($draft, 1);
        $this->assertSame(['draft', null], [$review->status->value, $review->number]);
        $this->assertSame('draft', CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $draft['id'])->value('sent_as'));

        // Issued and e-mailed to the customer, from Settings → Email's words.
        $emailed = $this->invoiceOf($emails, 1);
        $email   = DocumentEmail::query()->sole();
        $this->assertSame(['karim@example.test', null, $emailed->id], [$email->to, $email->sent_by, (int) $email->emailable_id]);
        $this->assertSame("Invoice {$emailed->number} from {$this->business->name}", $email->subject);
        Queue::assertPushed(SendDocumentEmail::class, 1);
        $this->assertSame('emailed', CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $emails['id'])->value('sent_as'));

        // No address: issued, and said why it was not e-mailed.
        $period = CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $silent['id'])->sole();
        $this->assertSame(['issued', 'Issued, not e-mailed: Nadia Islam has no e-mail address.'], [$period->sent_as, $period->note]);
        $this->assertSame('issued', $period->invoice->status->value);
    }

    public function test_tiers_taxes_usage_and_a_currency_without_its_rate(): void
    {
        $this->business->forceFill(['tax_mode' => Workspace::TAXES_ENABLED])->save();
        $vat = $this->business->taxRates()->create(['name' => 'VAT', 'code' => 'VAT10', 'rate' => '10', 'treatment' => 'standard', 'for_sales' => true, 'effective_from' => '2026-01-01']);
        $this->seat->forceFill(['sales_tax_id' => $vat->id])->save();
        $metric = $this->postJson('/api/v1/subscriptions/usage-metrics', ['code' => 'CALLS', 'name' => 'API Calls', 'unit' => 'call'])->assertCreated()->json('data');

        // 15 seats by graduated tiers: 10 at $10.00, 5 at $8.00 and a $5.00 fee - $145.00, each part a line of its own, taxed as its item.
        $team = $this->plan('TEAM', ['lines' => [['item_id' => $this->seat->id, 'billing_model' => 'graduated', 'quantity' => '15', 'tiers' => [
            ['up_to' => '10', 'unit_price' => '10', 'flat_fee' => '0'], ['up_to' => null, 'unit_price' => '8', 'flat_fee' => '5'],
        ]]]]);
        $tiered = $this->subscribe(['customer_plan_id' => $team['id'], 'lines' => [['quantity' => '15']], 'addons' => [], 'discount_type' => null]);

        // Usage alone: nothing to bill until it is recorded (Phase F).
        $usage   = $this->plan('USAGE', ['lines' => [['item_id' => $this->support->id, 'billing_model' => 'metered', 'usage_metric_id' => $metric['id'], 'included_quantity' => '0', 'unit_price' => '1']]]);
        $metered = $this->subscribe(['customer_plan_id' => $usage['id'], 'lines' => [['quantity' => null]], 'addons' => [], 'discount_type' => null]);

        // In euros, with no rate for the day: refused, kept with why, and made once there is one.
        $euro    = $this->plan('EURO', ['currency' => 'EUR', 'lines' => [['item_id' => $this->support->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '40']]]);
        $foreign = $this->subscribe(['customer_plan_id' => $euro['id'], 'lines' => [['quantity' => null]], 'addons' => [], 'discount_type' => null]);

        $this->runSchedule('Billed 2 periods.');

        $invoice = $this->invoiceOf($tiered, 1);
        $this->assertSame([['10.000', '10.00', 'Seat', 'VAT'], ['5.000', '8.00', 'Seat', 'VAT'], ['1.000', '5.00', null, 'VAT']],
            $invoice->lines->map(fn ($line) => [$line->quantity, $line->unit_price, $line->unit, $line->tax_name])->all());
        $this->assertSame(['Up to 10', 'Over 10', 'Flat fee, over 10'], $invoice->lines->map(fn ($line) => strtok($line->description, "\n"))->all());
        $this->assertSame(['145.00', '14.50', '159.50'], [(string) $invoice->subtotal, (string) $invoice->tax_total, (string) $invoice->grand_total]);

        $nothing = CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $metered['id'])->sole();
        $this->assertSame(['nothing', null], [$nothing->status, $nothing->sales_document_id]);

        $failed = CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $foreign['id'])->sole();
        $this->assertSame(['failed', 1], [$failed->status, $failed->attempts]);
        $this->assertStringStartsWith('There is no exchange rate for EUR on ', $failed->note);
        $this->assertSame(0, SalesDocument::query()->where('currency', 'EUR')->count());
        $this->getJson(self::SUBSCRIPTIONS."/{$foreign['id']}")->assertJsonPath('data.schedule.next_invoice_date', $this->today()->toDateString());

        // Tried again each run - logged once - and made once its rate is there.
        $this->runSchedule('Billed 0 periods.');
        $this->assertSame(2, $failed->fresh()->attempts);
        $this->assertSame(1, ActivityLog::query()->where('description', 'like', 'Could not make the invoice for subscription SUB-00003/1:%')->count());
        $this->business->exchangeRates()->create(['currency' => 'EUR', 'base_currency' => 'USD', 'rate' => '1.08', 'effective_date' => '2026-01-01']);
        $this->runSchedule('Billed 1 period.');
        $euros = $this->invoiceOf($foreign, 1);
        $this->assertSame(['EUR', '1.08000000', '40.00', 3], [$euros->currency, (string) $euros->exchange_rate, (string) $euros->grand_total, $failed->fresh()->attempts]);
        $this->assertSame([null, 'invoiced'], [$failed->fresh()->note, $failed->fresh()->status]);

        // A customer of their own tax treatment takes its rate on every line.
        $exempt = $this->business->taxRates()->create(['name' => 'Exempt', 'code' => 'EX', 'rate' => '0', 'treatment' => 'exempt', 'for_sales' => true, 'effective_from' => '2026-01-01']);
        $this->karim->forceFill(['tax_treatment' => 'exempt'])->save();
        $again = $this->subscribe(['customer_plan_id' => $team['id'], 'lines' => [['quantity' => '15']], 'addons' => [], 'discount_type' => null]);
        $this->runSchedule('Billed 1 period.');
        $this->assertSame([$exempt->id], $this->invoiceOf($again, 1)->lines->pluck('tax_rate_id')->unique()->values()->all());
    }

    public function test_missed_periods_are_caught_up_by_the_rule(): void
    {
        $weekly = $this->plan('WEEKLY', ['interval_unit' => 'week', 'lines' => [['item_id' => $this->support->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '30']]]);
        $fields = ['customer_plan_id' => $weekly['id'], 'lines' => [['quantity' => null]], 'addons' => [], 'discount_type' => null];

        // Started two weeks back, activated today: its periods from the start are billed now, not missed.
        $backdated = $this->subscribe([...$fields, 'start_date' => $this->today()->subWeeks(2)->toDateString()]);
        $current   = $this->subscribe($fields);
        $this->runSchedule('Billed 4 periods.');
        $this->assertSame([false, false, false], CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $backdated['id'])->orderBy('sequence')->pluck('late')->all());

        // Three weeks unseen - the app off, then the business suspended: nothing made meanwhile.
        $this->postJson('/api/v1/apps/subscriptions/deactivate')->assertOk();
        $this->travel(8)->days();
        $this->runSchedule('Billed 0 periods.');
        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();
        $this->business->forceFill(['status' => 'suspended'])->save();
        $this->travel(7)->days();
        $this->runSchedule('Billed 0 periods.');
        $this->business->forceFill(['status' => 'active'])->save();

        // Caught up on the third week's day, each missed one late - as drafts for review, as the settings now say.
        $this->putJson('/api/v1/business-settings/subscriptions', ['subscription_prefix' => 'SUB-', 'default_interval_count' => 1, 'default_interval_unit' => 'month', 'default_timing' => 'advance', 'missed_invoices' => 'draft'])->assertOk();
        $this->travel(6)->days();
        $this->runSchedule('Billed 6 periods.');
        $periods = CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $current['id'])->orderBy('sequence')->get();
        $this->assertSame([[false, 'issued'], [true, 'draft'], [true, 'draft'], [false, 'issued']], $periods->map(fn ($period) => [$period->late, $period->sent_as])->all());
        $this->assertSame('Made as a draft for review: its day was missed.', $periods[1]->note);
        $this->assertSame([1, 1, 1, 1], $periods->map(fn ($period) => SalesDocument::query()->whereKey($period->sales_document_id)->count())->all());
        $this->getJson(self::RECURRING.'?late=1')->assertOk()->assertJsonCount(4, 'data');
    }

    public function test_held_back_by_izsuite_none_is_made_and_those_missed_are_once_it_is_back(): void
    {
        $subscription = $this->subscribe(['addons' => []]);
        $this->holdBack(FeatureCatalog::RECURRING_INVOICES);
        $this->runSchedule('Billed 0 periods.');
        $this->postJson(self::SUBSCRIPTIONS."/{$subscription['id']}/invoice-now")->assertStatus(409)
            ->assertJsonPath('message', 'Recurring invoices are not available for your business right now. Those missed are made once they are.');
        $this->getJson(self::RECURRING)->assertOk()->assertJsonCount(0, 'data');

        $this->travel(3)->days();
        $this->giveBack(FeatureCatalog::RECURRING_INVOICES);
        $this->runSchedule('Billed 1 period.');
        $this->assertSame([true], CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $subscription['id'])->pluck('late')->all());
        $this->assertNotNull($this->invoiceOf($subscription, 1));
    }

    public function test_invoices_made_by_hand_under_generate_invoices(): void
    {
        $subscription = $this->subscribe(['invoice_method' => 'draft', 'addons' => []]);
        $draft        = $this->subscribe(['status' => 'draft', 'agreed' => false]);
        $this->runSchedule('Billed 1 period.');

        // Its next period now, ahead of its day: the schedule moves on past it.
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.view']));
        $this->postJson(self::SUBSCRIPTIONS."/{$subscription['id']}/invoice-now")->assertForbidden();
        $maker = $this->member(['subscriptions.invoices.generate']);
        Sanctum::actingAs($maker);
        $this->postJson(self::SUBSCRIPTIONS."/{$subscription['id']}/invoice-now")->assertCreated()
            ->assertJsonPath('message', 'Draft invoice made for SUB-00001/2, for review.')
            ->assertJsonPath('data.number', 2)
            ->assertJsonPath('data.late', false);
        $this->assertSame($maker->id, CustomerSubscriptionPeriod::query()->where('sequence', 1)->value('made_by'));
        $this->getJson(self::SUBSCRIPTIONS."/{$subscription['id']}")->assertJsonPath('data.schedule.next_invoice_date', $this->today()->addMonthsNoOverflow(2)->toDateString());
        $this->postJson(self::SUBSCRIPTIONS."/{$draft['id']}/invoice-now")->assertStatus(409)->assertJsonPath('message', 'SUB-00002 is a draft: it is invoiced once it is active.');

        // Its draft deleted in Sales: made again by hand, never by the schedule.
        $first = CustomerSubscriptionPeriod::query()->where('sequence', 0)->sole();
        $this->postJson(self::RECURRING."/{$first->id}/invoice-again")->assertStatus(409);
        Sanctum::actingAs($this->user);
        $this->deleteJson("/api/v1/sales/invoices/{$first->sales_document_id}")->assertOk();
        $this->assertNull($first->fresh()->sales_document_id);
        $this->runSchedule('Billed 0 periods.');
        $this->getJson(self::RECURRING.'?status=void')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson(self::RECURRING."/{$first->id}/invoice-again")->assertCreated()->assertJsonPath('message', 'Draft invoice made for SUB-00001/1, for review.');
        $remade = $first->fresh()->invoice;
        $this->assertSame('draft', $remade->status->value);

        // Issued, then voided: made again; the void one stays as it was.
        $this->postJson("/api/v1/sales/invoices/{$remade->id}/issue")->assertOk();
        $this->postJson(self::RECURRING."/{$first->id}/invoice-again")->assertStatus(409)->assertJsonPath('message', "SUB-00001/1 has its invoice {$remade->fresh()->number} already. Void it in Sales first, to invoice it again.");
        $this->postJson("/api/v1/sales/invoices/{$remade->id}/void", ['reason' => 'Billed the wrong seats'])->assertOk();
        $this->postJson(self::RECURRING."/{$first->id}/invoice-again")->assertCreated();
        $this->assertNotSame($remade->id, $first->fresh()->sales_document_id);
        $this->assertSame('void', $remade->fresh()->status->value);
        $this->assertSame($first->id, $remade->fresh()->lines->first()->customer_subscription_period_id);
        // Each time told by what was made then - never the invoice it replaced.
        $this->assertSame(2, ActivityLog::query()->where('description', 'like', 'Invoiced again: made a draft invoice for subscription SUB-00001/1 (%')->count());
    }

    public function test_the_recurring_invoices_page(): void
    {
        $dhaka = $this->subscribe();
        $ctg   = $this->subscribe(['location_id' => $this->chattogram->id, 'invoice_method' => 'draft']);
        $this->runSchedule('Billed 2 periods.');

        $this->getJson(self::RECURRING)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.subscription.number', 'SUB-00002')
            ->assertJsonPath('data.0.subscription.customer', 'Karim Rahman')
            ->assertJsonPath('data.0.invoice.status', 'draft')
            ->assertJsonPath('data.1.invoice.grand_total', '358.00');
        $this->getJson(self::RECURRING.'?status=review')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.subscription.number', 'SUB-00002');
        $this->getJson(self::RECURRING.'?status=issued')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.subscription.number', 'SUB-00001');
        $number = $this->invoiceOf($dhaka, 1)->number;
        $this->getJson(self::RECURRING.'?search='.$number)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson(self::RECURRING.'?status=lost')->assertUnprocessable();

        // A member at Chattogram sees its own; without Sales Values, no amounts.
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.view'], [$this->chattogram->id]));
        $this->getJson(self::RECURRING)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.invoice.grand_total', null);
        $this->getJson(self::SUBSCRIPTIONS."/{$dhaka['id']}/invoices")->assertNotFound();
        $this->invoicesOf($ctg)->assertJsonCount(1, 'data');
    }

    public function test_a_reviewed_draft_keeps_what_its_lines_bill(): void
    {
        $subscription = $this->subscribe(['invoice_method' => 'draft', 'addons' => []]);
        $this->runSchedule('Billed 1 period.');
        $period  = CustomerSubscriptionPeriod::query()->sole();
        $invoice = $this->getJson("/api/v1/sales/invoices/{$period->sales_document_id}")->assertOk()->assertJsonPath('data.lines.0.subscription_period_id', $period->id)->json('data');

        // Reviewed in Sales: a line repriced, one added, another's period sent that is not this invoice's.
        $other = CustomerSubscriptionPeriod::query()->forceCreate([
            'workspace_id' => $this->business->id, 'customer_subscription_id' => $this->subscribe(['addons' => []])['id'], 'sequence' => 5,
            'starts_on' => '2026-01-01', 'ends_on' => '2026-01-31', 'bill_on' => '2026-01-01', 'status' => 'failed',
        ]);
        $lines = array_map(fn (array $line) => ['subscription_period_id' => $line['subscription_period_id'], 'item_id' => $line['item_id'], 'name' => $line['name'], 'description' => $line['description'], 'quantity' => $line['quantity'], 'unit_price' => $line['unit_price']], $invoice['lines']);
        $lines[1]['unit_price'] = '9.50';
        $lines[] = ['subscription_period_id' => $other->id, 'name' => 'Set-up visit', 'quantity' => '1', 'unit_price' => '25'];
        $this->putJson("/api/v1/sales/invoices/{$invoice['id']}", [
            'contact_id' => $this->karim->id, 'location_id' => $this->dhaka->id, 'document_date' => $invoice['document_date'], 'due_date' => $invoice['due_date'], 'currency' => 'USD', 'lines' => $lines,
        ])->assertOk()
            ->assertJsonPath('data.lines.*.subscription_period_id', [$period->id, $period->id, null]);

        // Made in Sales, a document's lines bill no subscription.
        $this->postJson('/api/v1/sales/invoices', ['contact_id' => $this->karim->id, 'location_id' => $this->dhaka->id, 'document_date' => $this->today()->toDateString(), 'currency' => 'USD', 'lines' => [
            ['subscription_period_id' => $period->id, 'name' => 'Extra visit', 'quantity' => '1', 'unit_price' => '10'],
        ]])->assertCreated()->assertJsonPath('data.lines.0.subscription_period_id', null);
        $this->assertSame(CustomerSubscription::ACTIVE, CustomerSubscription::query()->find($subscription['id'])->status);
    }
}
