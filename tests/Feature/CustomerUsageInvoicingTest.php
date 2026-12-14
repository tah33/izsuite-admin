<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\CustomerSubscriptionLine;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\CustomerUsageMetric;
use App\Models\User\CustomerUsageRecord;
use App\Models\User\Item;
use App\Models\User\Location;
use App\Models\User\SalesDocument;
use App\Models\User\SalesDocumentLine;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use App\Repositories\User\CustomerSubscriptionRepository;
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
 * Doc 20 Phase F2: metered invoicing (section 20.23) - a billing period's
 * approved usage billed once it has ended, on its subscription's next
 * invoice (in arrears, its own):
 *
 * - its included usage first, the rest at its line's price, a line of its
 *   own for each period and metric - by its lines as its own invoice had
 *   them, each metric once;
 * - its records Invoiced, approved again once that invoice is voided, and
 *   billed again as its period is invoiced again;
 * - its days taking no more usage once billed - nor any waiting approved;
 * - an ended subscription's last usage on an invoice of its own;
 * - combined invoices billing each subscription's usage.
 */
class CustomerUsageInvoicingTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const SUBSCRIPTIONS = '/api/v1/subscriptions/subscriptions';

    private const USAGE = '/api/v1/subscriptions/usage';

    private const RECURRING = '/api/v1/subscriptions/recurring-invoices';

    private User $user;

    private Workspace $business;

    private Location $dhaka;

    private Contact $karim;

    private Item $support;

    /** @var array<string, CustomerUsageMetric> */
    private array $metrics = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Mail::fake();

        $this->offerSalesLite();
        $subscriptions = Application::create(['app_key' => 'subscriptions', 'name' => 'Subscriptions', 'family_key' => 'subscriptions', 'edition' => 'full', 'category_id' => Application::sole()->category_id, 'sort_order' => 2]);
        $subscriptions->packages()->attach(Package::pluck('id'));

        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD', 'date_format' => 'd M Y'])->save();
        $this->business->package()->associate(Package::where('key', 'premium')->sole())->save();

        $this->dhaka   = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK']);
        $this->karim   = $this->business->contacts()->create(['name' => 'Karim Rahman', 'role' => 'customer', 'email' => 'karim@example.test', 'customer_payment_terms' => 7]);
        $this->support = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Support Hours', 'unit' => 'Hour', 'sale_price' => '50']);

        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();

        foreach ([['CALLS', 'API Calls', 'call'], ['STORAGE', 'Storage', 'GB']] as [$code, $name, $unit]) {
            $this->postJson('/api/v1/subscriptions/usage-metrics', ['code' => $code, 'name' => $name, 'unit' => $unit])->assertCreated();
            $this->metrics[$code] = CustomerUsageMetric::query()->where('code', $code)->sole();
        }

        $this->travelToDay('2027-01-01');
    }

    /** Usage: support at $50.00 monthly in advance, 1,000 API calls included at $0.02 a call - and an add-on, 10 GB of storage included at $0.50 a GB. */
    private function plan(array $fields = []): array
    {
        return $this->postJson('/api/v1/subscriptions/plans', [
            'code' => 'USE', 'name' => 'Usage', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active',
            'lines'  => [
                ['item_id' => $this->support->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '50'],
                $this->metered('API calls', 'CALLS', '1000', '0.02'),
            ],
            'addons' => [$this->metered('Storage', 'STORAGE', '10', '0.50')],
            ...$fields,
        ])->assertCreated()->json('data');
    }

    private function metered(string $description, string $code, string $included, string $price): array
    {
        return ['item_id' => $this->support->id, 'description' => $description, 'billing_model' => 'metered', 'usage_metric_id' => $this->metrics[$code]->id, 'included_quantity' => $included, 'unit_price' => $price];
    }

    /** Karim on $plan at Dhaka from today, anchored on it, with its first add-on, activated at once and issued automatically - as $fields say otherwise. */
    private function subscribe(array $plan, array $fields = []): array
    {
        $today = $this->today();

        return $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => $this->karim->id, 'customer_plan_id' => $plan['id'], 'plan_version' => $plan['version'], 'location_id' => $this->dhaka->id,
            'start_date' => $today, 'anchor_date' => $today,
            'lines' => [['quantity' => null], ['quantity' => null]], 'addons' => [['index' => 0]],
            'invoice_method' => 'issue', 'status' => 'active', 'agreed' => true,
            ...$fields,
        ])->assertCreated()->json('data');
    }

    /** $quantity of metric $code used by $subscription on $day - as $fields say otherwise. */
    private function record(array $subscription, string $code, string $quantity, string $day, array $fields = []): TestResponse
    {
        return $this->postJson(self::SUBSCRIPTIONS."/{$subscription['id']}/usage", ['usage_metric_id' => $this->metrics[$code]->id, 'used_on' => $day, 'quantity' => $quantity, ...$fields]);
    }

    /** The schedule's hourly run, as the scheduler runs it - no one signed in - then signed in again. */
    private function runSchedule(string $output): void
    {
        $this->app['auth']->forgetGuards();
        $this->artisan('customer-subscriptions:invoice')->expectsOutput($output)->assertSuccessful();
        Sanctum::actingAs($this->user);
    }

    /** $subscription's billing period numbered $sequence, from 0. */
    private function rowOf(array $subscription, int $sequence): CustomerSubscriptionPeriod
    {
        return CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $subscription['id'])->where('kind', 'period')->where('sequence', $sequence)->sole();
    }

    private function invoiceOf(CustomerSubscriptionPeriod $period): SalesDocument
    {
        return SalesDocument::query()->with('lines')->findOrFail($period->fresh()->sales_document_id);
    }

    /** Its usage lines: each one's description, quantity, price and amount. */
    private function usageLines(SalesDocument $invoice): array
    {
        return $invoice->lines->where('customer_subscription_charge', 'usage')
            ->map(fn (SalesDocumentLine $line) => [$line->description, (string) $line->quantity, (string) $line->unit_price, (string) $line->amount])
            ->values()->all();
    }

    /** Usage $number's id - of the subscription first made. */
    private function usageId(int $number): int
    {
        return CustomerUsageRecord::query()->where('number', $number)->orderBy('id')->firstOrFail()->id;
    }

    /** Each usage record's billing period, by number. */
    private function billedBy(): array
    {
        return CustomerUsageRecord::query()->orderBy('number')->pluck('billed_period_id')->map(fn ($id) => $id === null ? null : (int) $id)->all();
    }

    private function member(array $permissions): User
    {
        $user   = User::factory()->create(['first_name' => 'Rina', 'last_name' => 'Akter']);
        $role   = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => Permissions::expand($permissions)]);
        $this->business->members()->create(['user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);

        return $user;
    }

    private function today(): string
    {
        return app(BusinessCalendar::class)->today($this->business)->toDateString();
    }

    private function travelToDay(string $day): void
    {
        $this->travelTo(CarbonImmutable::parse("{$day} 09:00", app(BusinessCalendar::class)->timezone($this->business)));
    }

    private function logged(string $description): void
    {
        $this->assertTrue(ActivityLog::query()->where('description', $description)->exists(), "Not logged: {$description}");
    }

    public function test_a_periods_approved_usage_is_billed_on_the_next_invoice_over_what_it_includes_and_its_days_take_no_more(): void
    {
        $sub = $this->subscribe($this->plan());
        $this->runSchedule('Billed 1 period.');

        // January, billed in advance, has no usage to bill yet - its metered lines kept as it was invoiced.
        $january = $this->rowOf($sub, 0);
        $this->assertNull($january->usage_until);
        $this->assertSame([[$this->metrics['CALLS']->id, false, '1000.000', '0.02'], [$this->metrics['STORAGE']->id, true, '10.000', '0.50']], array_map(fn (array $line) => [$line['metric_id'], $line['addon'], $line['included'], $line['unit_price']], $january->usage_lines));
        $this->assertSame(['period'], $this->invoiceOf($january)->lines->pluck('customer_subscription_charge')->all());

        $this->travelToDay('2027-01-25');
        $this->record($sub, 'CALLS', '600', '2027-01-05')->assertCreated();
        $this->record($sub, 'CALLS', '700.5', '2027-01-20')->assertCreated();
        $this->record($sub, 'STORAGE', '12.5', '2027-01-19')->assertCreated();
        Sanctum::actingAs($this->member(['subscriptions.usage.record']));
        $this->record($sub, 'CALLS', '200', '2027-01-25')->assertCreated();
        Sanctum::actingAs($this->user);

        // February's invoice bills January's approved usage over what it includes - not what waits.
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 1 period.');
        $february = $this->rowOf($sub, 1);
        $invoice  = $this->invoiceOf($february);
        $this->assertSame(['2027-01-01', '2027-01-31'], [$february->usage_from->toDateString(), $february->usage_until->toDateString()]);
        $this->assertSame([
            ["API calls\nAPI Calls: 1,300.5 used, 1,000 included\nSUB-00001/1: 01 Jan 2027 to 31 Jan 2027", '300.500', '0.02', '6.01'],
            ["Storage\nStorage: 12.5 used, 10 included\nSUB-00001/1: 01 Jan 2027 to 31 Jan 2027", '2.500', '0.50', '1.25'],
        ], $this->usageLines($invoice));
        $usage = $invoice->lines->where('customer_subscription_charge', 'usage')->values();
        $this->assertSame([['Support Hours', 'call', $february->id], ['Support Hours', 'GB', $february->id]], $usage->map(fn (SalesDocumentLine $line) => [$line->name, $line->unit, (int) $line->customer_subscription_period_id])->all());
        $this->assertSame([$february->id, $february->id, $february->id, null], $this->billedBy());
        $this->logged("Issued invoice {$invoice->number} for subscription SUB-00001/2 (01 Feb 2027 to 28 Feb 2027)");

        // Invoiced, with its invoice; the card's January billed on it, February under way.
        $page = $this->getJson(self::USAGE.'?status=invoiced')->assertOk()->assertJsonPath('data.0.status', 'invoiced')->assertJsonPath('data.0.invoice.number', $invoice->number);
        $this->assertSame([2, 3, 1], array_column($page->json('data'), 'number'));
        $this->assertSame([], $this->getJson(self::USAGE.'?status=approved')->json('data'));
        $this->assertSame([4], array_column($this->getJson(self::USAGE.'?status=pending')->json('data'), 'number'));
        $this->getJson(self::SUBSCRIPTIONS."/{$sub['id']}/usage")->assertOk()
            ->assertJsonPath('data.0.number', 2)->assertJsonPath('data.0.billed', null)
            ->assertJsonPath('data.1.number', 1)->assertJsonPath('data.1.billed.invoice.number', $invoice->number)->assertJsonPath('data.1.lines.0.amount', '6.01');

        // Its days take no more: none recorded, none waiting approved, none invoiced reversed.
        $this->record($sub, 'CALLS', '5', '2027-01-31')->assertUnprocessable()
            ->assertJsonPath('errors.used_on.0', "SUB-00001's usage of 01 Jan 2027 to 31 Jan 2027 is billed already, on invoice {$invoice->number}: no more is recorded for those days.");
        $this->record($sub, 'CALLS', '5', '2027-02-01')->assertCreated();
        $this->postJson(self::USAGE.'/'.$this->usageId(4).'/approve')->assertStatus(409)
            ->assertJsonPath('message', "Usage 4 of SUB-00001 is for 25 Jan 2027, whose usage is billed already, on invoice {$invoice->number}: reject it, or void that invoice first.");
        $this->postJson(self::USAGE.'/'.$this->usageId(1).'/reverse', ['reason' => 'Counted twice'])->assertStatus(409)
            ->assertJsonPath('message', "Usage 1 of SUB-00001 is invoiced, on invoice {$invoice->number}: void that invoice first to reverse it.");
        $this->postJson(self::USAGE.'/'.$this->usageId(4).'/reject', ['reason' => 'Billed without it'])->assertOk()->assertJsonPath('data.status', 'rejected');
    }

    public function test_usage_on_an_invoice_since_voided_is_approved_again_and_billed_again_as_its_period_is_invoiced_again(): void
    {
        $sub = $this->subscribe($this->plan());
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-01-25');
        $this->record($sub, 'CALLS', '600', '2027-01-05')->assertCreated();
        $this->record($sub, 'CALLS', '700.5', '2027-01-20')->assertCreated();
        Sanctum::actingAs($this->member(['subscriptions.usage.record']));
        $this->record($sub, 'CALLS', '200', '2027-01-25')->assertCreated();
        Sanctum::actingAs($this->user);

        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 1 period.');
        $february = $this->rowOf($sub, 1);
        $voided   = $this->invoiceOf($february);
        $this->postJson("/api/v1/sales/invoices/{$voided->id}/void", ['reason' => 'Usage counted twice'])->assertOk();

        // Approved again: its days take usage, what waits is approved, a wrong one reversed.
        $this->getJson(self::USAGE.'?status=approved')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.invoice', null);
        $this->getJson(self::SUBSCRIPTIONS."/{$sub['id']}/usage")->assertJsonPath('data.1.billed', null);
        $this->record($sub, 'CALLS', '299.5', '2027-01-31')->assertCreated();
        $this->postJson(self::USAGE.'/'.$this->usageId(3).'/approve')->assertOk()->assertJsonPath('data.status', 'approved');
        $this->postJson(self::USAGE.'/'.$this->usageId(1).'/reverse', ['reason' => 'Counted twice by the gateway'])->assertOk();

        // Invoiced again: the same days, their usage as it now stands - 700.5 + 200 + 299.5 calls.
        $this->postJson(self::RECURRING."/{$february->id}/invoice-again")->assertCreated();
        $again = $this->invoiceOf($february);
        $this->assertNotSame($voided->id, $again->id);
        $this->assertSame([["API calls\nAPI Calls: 1,200 used, 1,000 included\nSUB-00001/1: 01 Jan 2027 to 31 Jan 2027", '200.000', '0.02', '4.00']], $this->usageLines($again));
        $this->assertSame([null, $february->id, $february->id, $february->id], $this->billedBy());
        $this->getJson(self::USAGE.'?status=invoiced')->assertJsonCount(3, 'data')->assertJsonPath('data.0.invoice.number', $again->number);
        $this->logged("Invoiced again: issued invoice {$again->number} for subscription SUB-00001/2 (01 Feb 2027 to 28 Feb 2027)");
    }

    public function test_the_usage_a_voided_invoice_billed_waits_for_its_period_to_be_invoiced_again_though_a_later_one_billed(): void
    {
        $sub = $this->subscribe($this->plan());
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-01-10');
        $this->record($sub, 'CALLS', '1500', '2027-01-10')->assertCreated();
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-02-10');
        $this->record($sub, 'CALLS', '1100', '2027-02-10')->assertCreated();
        $this->travelToDay('2027-03-01');
        $this->runSchedule('Billed 1 period.');

        // February's invoice voided after March's billed February's usage: January's usage waits for February to be invoiced again.
        $february = $this->rowOf($sub, 1);
        $march    = $this->rowOf($sub, 2);
        $billed   = $this->invoiceOf($march);
        $this->postJson('/api/v1/sales/invoices/'.$february->fresh()->sales_document_id.'/void', ['reason' => 'Wrong plan'])->assertOk();
        $this->record($sub, 'CALLS', '100', '2027-01-01')->assertCreated();
        $this->runSchedule('Billed 0 periods.');

        $this->postJson(self::RECURRING."/{$february->id}/invoice-again")->assertCreated();
        $this->assertSame([["API calls\nAPI Calls: 1,600 used, 1,000 included\nSUB-00001/1: 01 Jan 2027 to 31 Jan 2027", '600.000', '0.02', '12.00']], $this->usageLines($this->invoiceOf($february)));
        $this->assertSame([['2027-01-01', '2027-01-31'], ['2027-02-01', '2027-02-28']], [[$february->fresh()->usage_from->toDateString(), $february->fresh()->usage_until->toDateString()], [$march->fresh()->usage_from->toDateString(), $march->fresh()->usage_until->toDateString()]]);
        $this->assertSame([["API calls\nAPI Calls: 1,100 used, 1,000 included\nSUB-00001/2: 01 Feb 2027 to 28 Feb 2027", '100.000', '0.02', '2.00']], $this->usageLines($this->invoiceOf($march)));
        $this->assertSame($billed->id, $this->invoiceOf($march)->id);
        $this->assertSame([$february->id, $march->id, $february->id], $this->billedBy());

        // Its first day takes no more usage, as its last.
        $this->record($sub, 'CALLS', '5', '2027-01-01')->assertUnprocessable()->assertJsonValidationErrors(['used_on']);
        $this->record($sub, 'CALLS', '5', '2027-02-28')->assertUnprocessable()->assertJsonValidationErrors(['used_on']);
    }

    public function test_an_ended_subscriptions_usage_a_voided_invoice_billed_is_not_billed_as_its_last(): void
    {
        $sub = $this->subscribe($this->plan());
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-01-10');
        $this->record($sub, 'CALLS', '1500', '2027-01-10')->assertCreated();
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 1 period.');
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/cancellation", ['when' => 'period_end', 'reason' => 'Closing down', 'requested_by' => 'customer'])->assertSuccessful();

        // No usage in February: nothing to bill as its last.
        $this->travelToDay('2027-03-01');
        $this->runSchedule('Billed 0 periods.');

        // February's invoice voided once it ended: January's usage is not billed again - nothing more is invoiced for it - nor as its last.
        $this->postJson('/api/v1/sales/invoices/'.$this->rowOf($sub, 1)->sales_document_id.'/void', ['reason' => 'Disputed'])->assertOk();
        $this->record($sub, 'CALLS', '50', '2027-01-20')->assertCreated();
        $this->runSchedule('Billed 0 periods.');
        $this->assertSame([], app(CustomerSubscriptionRepository::class)->endedWithUsageIds($this->business));
        $this->assertSame(0, CustomerSubscriptionPeriod::query()->where('kind', 'usage')->count());
        $this->postJson(self::RECURRING.'/'.$this->rowOf($sub, 1)->id.'/invoice-again')->assertStatus(409);

        // Usage of February, approved since, is.
        $this->record($sub, 'CALLS', '1200', '2027-02-20')->assertCreated();
        $this->assertSame([$sub['id']], app(CustomerSubscriptionRepository::class)->endedWithUsageIds($this->business));
        $this->runSchedule('Billed 1 period.');
        $this->assertSame([["API calls\nAPI Calls: 1,200 used, 1,000 included\nSUB-00001/2: 01 Feb 2027 to 28 Feb 2027", '200.000', '0.02', '4.00']], $this->usageLines($this->invoiceOf(CustomerSubscriptionPeriod::query()->where('kind', 'usage')->sole())));
    }

    public function test_billed_in_arrears_a_periods_own_invoice_bills_its_usage(): void
    {
        $sub = $this->subscribe($this->plan(['code' => 'ARR', 'name' => 'Arrears', 'timing' => 'arrears']));
        $this->runSchedule('Billed 0 periods.');
        $this->travelToDay('2027-01-10');
        $this->record($sub, 'CALLS', '1500', '2027-01-10')->assertCreated();

        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 1 period.');
        $january = $this->rowOf($sub, 0);
        $invoice = $this->invoiceOf($january);
        $this->assertSame(['2027-01-01', '2027-01-31'], [$january->usage_from->toDateString(), $january->usage_until->toDateString()]);
        $this->assertSame([['period', '50.00'], ['usage', '10.00']], $invoice->lines->map(fn (SalesDocumentLine $line) => [$line->customer_subscription_charge, (string) $line->amount])->all());
        $this->record($sub, 'CALLS', '1', '2027-01-31')->assertUnprocessable()->assertJsonValidationErrors(['used_on']);
    }

    public function test_a_subscription_that_ended_bills_its_last_usage_on_an_invoice_of_its_own_invoiced_again_once_voided(): void
    {
        $sub = $this->subscribe($this->plan());
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-02-10');
        $this->record($sub, 'CALLS', '1250', '2027-02-10')->assertCreated();
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/cancellation", ['when' => 'period_end', 'reason' => 'Chose another provider', 'requested_by' => 'customer'])->assertSuccessful();

        // March is not billed - it is cancelled from then - but February's usage is, on an invoice of its own.
        $this->travelToDay('2027-03-01');
        $this->runSchedule('Billed 1 period.');
        $row     = CustomerSubscriptionPeriod::query()->where('kind', 'usage')->sole();
        $invoice = $this->invoiceOf($row);
        $this->assertSame(['invoiced', '2027-02-01', '2027-02-28', '2027-02-01', '2027-02-28', '2027-03-01'], [$row->status, $row->starts_on->toDateString(), $row->ends_on->toDateString(), $row->usage_from->toDateString(), $row->usage_until->toDateString(), $row->bill_on->toDateString()]);
        $this->assertSame([["API calls\nAPI Calls: 1,250 used, 1,000 included\nSUB-00001/2: 01 Feb 2027 to 28 Feb 2027", '250.000', '0.02', '5.00']], $this->usageLines($invoice));
        $this->assertSame(1, $invoice->lines->count());
        $this->assertSame("Made by Subscriptions for SUB-00001's last usage (SUB-00001/Usage), once it ended: 01 Feb 2027 to 28 Feb 2027.", $invoice->internal_notes);
        $this->logged("Issued invoice {$invoice->number} for subscription SUB-00001/Usage (01 Feb 2027 to 28 Feb 2027)");
        $this->getJson(self::RECURRING)->assertOk()->assertJsonPath('data.0.kind', 'usage')->assertJsonPath('data.0.invoice.number', $invoice->number);

        // Once: nothing more, and its days take no more usage.
        $this->travelToDay('2027-03-02');
        $this->runSchedule('Billed 0 periods.');
        $this->record($sub, 'CALLS', '5', '2027-02-27')->assertUnprocessable()->assertJsonValidationErrors(['used_on']);

        // Voided, it is invoiced again, though its subscription ended - with what was recorded meanwhile.
        $this->postJson("/api/v1/sales/invoices/{$invoice->id}/void", ['reason' => 'Some calls were missed'])->assertOk();
        $this->record($sub, 'CALLS', '5', '2027-02-27')->assertCreated();
        $this->postJson(self::RECURRING."/{$row->id}/invoice-again")->assertCreated();
        $this->assertSame([["API calls\nAPI Calls: 1,255 used, 1,000 included\nSUB-00001/2: 01 Feb 2027 to 28 Feb 2027", '255.000', '0.02', '5.10']], $this->usageLines($this->invoiceOf($row)));
        $this->runSchedule('Billed 0 periods.');
    }

    public function test_a_period_whose_usage_is_within_what_it_includes_bills_nothing_and_its_days_take_no_more(): void
    {
        $plan = $this->plan(['code' => 'MET', 'name' => 'Metered', 'lines' => [$this->metered('API calls', 'CALLS', '1000', '0.02')], 'addons' => []]);
        $sub  = $this->subscribe($plan, ['lines' => [['quantity' => null]], 'addons' => []]);
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-01-10');
        $this->record($sub, 'CALLS', '500', '2027-01-10')->assertCreated();

        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 1 period.');
        $february = $this->rowOf($sub, 1);
        $this->assertSame(['nothing', 'Nothing to bill: its lines are billed by their usage.', '2027-01-31'], [$february->status, $february->note, $february->usage_until->toDateString()]);
        $this->record($sub, 'CALLS', '5', '2027-01-31')->assertUnprocessable()
            ->assertJsonPath('errors.used_on.0', "SUB-00001's usage of 01 Jan 2027 to 31 Jan 2027 is billed already, with nothing over what it includes: no more is recorded for those days.");
        $this->getJson(self::USAGE)->assertOk()->assertJsonPath('data.0.status', 'approved')->assertJsonPath('data.0.invoice', null);
        $this->getJson(self::SUBSCRIPTIONS."/{$sub['id']}/usage")->assertOk()->assertJsonPath('data.1.billed.invoice', null)->assertJsonPath('data.1.lines.0.amount', '0.00');
    }

    public function test_a_periods_usage_is_billed_by_its_lines_as_it_was_invoiced_each_metric_once(): void
    {
        $sub = $this->subscribe($this->plan(['addons' => [$this->metered('More calls', 'CALLS', '500', '0.01')]]));
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-01-20');
        $this->record($sub, 'CALLS', '2000', '2027-01-20')->assertCreated();

        // Its line changed since January was invoiced: January's usage is billed as January's lines were - its add-on's calls with its line's.
        CustomerSubscriptionLine::query()->where('customer_subscription_id', $sub['id'])->where('billing_model', 'metered')->where('is_addon', false)->update(['unit_price' => '0.05', 'included_quantity' => '100']);
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 1 period.');
        $this->assertSame([["API calls\nAPI Calls: 2,000 used, 1,500 included\nSUB-00001/1: 01 Jan 2027 to 31 Jan 2027", '500.000', '0.02', '10.00']], $this->usageLines($this->invoiceOf($this->rowOf($sub, 1))));

        $card = $this->getJson(self::SUBSCRIPTIONS."/{$sub['id']}/usage")->assertOk();
        $this->assertSame([[2, '600.000', '0.05'], [1, '1500.000', '0.02']], array_map(fn (array $period) => [$period['number'], $period['lines'][0]['included'], $period['lines'][0]['unit_price']], $card->json('data')));
        $this->assertSame([1, 1], array_map(fn (array $period) => count($period['lines']), $card->json('data')));
    }

    public function test_a_combined_invoice_bills_each_subscriptions_usage(): void
    {
        $this->putJson('/api/v1/business-settings/subscriptions', ['subscription_prefix' => 'SUB-', 'default_interval_count' => 1, 'default_interval_unit' => 'month', 'default_timing' => 'advance', 'consolidate_invoices' => true])->assertOk();
        $plan   = $this->plan();
        $first  = $this->subscribe($plan);
        $second = $this->subscribe($plan);
        $this->runSchedule('Billed 2 periods.');
        $this->travelToDay('2027-01-20');
        $this->record($first, 'CALLS', '1100', '2027-01-20')->assertCreated();
        $this->record($second, 'STORAGE', '14', '2027-01-20')->assertCreated();

        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 2 periods.');
        $invoice = $this->invoiceOf($this->rowOf($first, 1));
        $this->assertSame($invoice->id, $this->invoiceOf($this->rowOf($second, 1))->id);
        $this->assertSame([
            ["API calls\nAPI Calls: 1,100 used, 1,000 included\nSUB-00001/1: 01 Jan 2027 to 31 Jan 2027", '100.000', '0.02', '2.00'],
            ["Storage\nStorage: 14 used, 10 included\nSUB-00002/1: 01 Jan 2027 to 31 Jan 2027", '4.000', '0.50', '2.00'],
        ], $this->usageLines($invoice));
        $this->assertSame([$this->rowOf($first, 1)->id, $this->rowOf($second, 1)->id], $this->billedBy());
    }
}
