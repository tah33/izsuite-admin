<?php

namespace Tests\Feature;

use App\Enums\DocumentType;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionChange;
use App\Models\User\CustomerSubscriptionPeriod;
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
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 20 Phase D2b: an active subscription's quantities and add-ons changed
 * (section 20.17's "Changing quantity" and "Adding or removing an add-on"):
 *
 * - shown first, then made today: charged at once on an invoice of their
 *   own, or added to its next invoice; credited on a credit note of the
 *   period's invoice; under No proration, nothing billed;
 * - at its next renewal: scheduled, one at a time, cancelled, or made as
 *   that period starts - billed in arrears, once the period before is;
 * - what waits for its next renewal, and what is refused.
 */
class CustomerSubscriptionChangesTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const SUBSCRIPTIONS = '/api/v1/subscriptions/subscriptions';

    private const RECURRING = '/api/v1/subscriptions/recurring-invoices';

    private const PLANS = '/api/v1/subscriptions/plans';

    private User $user;

    private Workspace $business;

    private Location $dhaka;

    private Contact $karim;

    /** @var array<string, Item> */
    private array $items = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);

        $this->offerSalesLite();
        $subscriptions = Application::create(['app_key' => 'subscriptions', 'name' => 'Subscriptions', 'family_key' => 'subscriptions', 'edition' => 'full', 'category_id' => Application::sole()->category_id, 'sort_order' => 50, 'is_active' => true, 'status' => 'available']);
        $subscriptions->packages()->attach(Package::pluck('id'));

        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD', 'date_format' => 'd M Y'])->save();
        $this->business->package()->associate(Package::where('key', 'premium')->sole())->save();

        $this->dhaka = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK']);
        $this->karim = $this->business->contacts()->create(['name' => 'Karim Rahman', 'role' => 'customer', 'email' => 'karim@example.test', 'customer_payment_terms' => 7]);

        foreach ([['support', 'Support Hours', 'Hour', '50'], ['seat', 'Cloud Seat', 'Seat', '10'], ['priority', 'Priority Support', 'Month', '30'], ['storage', 'Extra Storage', 'GB', '5'], ['migration', 'Migration', 'Job', '100']] as [$key, $name, $unit, $price]) {
            $this->items[$key] = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => $name, 'unit' => $unit, 'sale_price' => $price]);
        }

        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();

        // 1 Jan 2027: its first period, January, invoiced as it starts.
        $this->travelTo(CarbonImmutable::parse('2027-01-01 09:00', app(BusinessCalendar::class)->timezone($this->business)));
    }

    /**
     * Charged or credited at once: 2 support hours at $50.00 and seats at
     * $10.00 monthly in advance; its add-ons Priority Support ($30.00 a
     * month), Extra Storage ($5.00 a GB) and a Migration ($100.00 once) - as
     * $fields say otherwise.
     */
    private function plan(array $fields = []): array
    {
        return $this->postJson(self::PLANS, [
            'code' => 'CHG', 'name' => 'Changeable', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active',
            'proration' => 'immediate',
            'lines'     => [
                ['item_id' => $this->items['support']->id, 'billing_model' => 'fixed', 'quantity' => '2', 'unit_price' => '50'],
                ['item_id' => $this->items['seat']->id, 'billing_model' => 'per_unit', 'quantity' => '5', 'unit_price' => '10'],
            ],
            'addons'    => [
                ['item_id' => $this->items['priority']->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '30'],
                ['item_id' => $this->items['storage']->id, 'billing_model' => 'per_unit', 'quantity' => '10', 'unit_price' => '5'],
                ['item_id' => $this->items['migration']->id, 'billing_model' => 'one_time', 'charge_kind' => 'installation', 'quantity' => '1', 'unit_price' => '100'],
            ],
            ...$fields,
        ])->assertCreated()->json('data');
    }

    /** Karim on $plan at Dhaka from today, anchored on it, 8 seats, activated at once and issued automatically - as $fields say otherwise. */
    private function subscribe(array $plan, array $fields = []): array
    {
        $today = app(BusinessCalendar::class)->today($this->business)->toDateString();

        return $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => $this->karim->id, 'customer_plan_id' => $plan['id'], 'plan_version' => $plan['version'], 'location_id' => $this->dhaka->id,
            'start_date' => $today, 'anchor_date' => $today,
            'lines' => [['quantity' => null], ['quantity' => '8']], 'addons' => [],
            'invoice_method' => 'issue', 'status' => 'active', 'agreed' => true,
            ...$fields,
        ])->assertCreated()->json('data');
    }

    /** The schedule's run on 1 Jan, then 16 Jan 2027: 16 of January's 31 days left. */
    private function toMidJanuary(string $billed): void
    {
        $this->runSchedule($billed);
        $this->travelTo(CarbonImmutable::parse('2027-01-16 09:00', app(BusinessCalendar::class)->timezone($this->business)));
    }

    private function travelToDay(string $day): void
    {
        $this->travelTo(CarbonImmutable::parse("{$day} 09:00", app(BusinessCalendar::class)->timezone($this->business)));
    }

    /** The schedule's hourly run, as the scheduler runs it - no one signed in. */
    private function runSchedule(string $output): void
    {
        $this->app['auth']->forgetGuards();
        $this->artisan('customer-subscriptions:invoice')->expectsOutput($output)->assertSuccessful();
        Sanctum::actingAs($this->user);
    }

    private function change(array $subscription, array $data, bool $preview = false): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(self::SUBSCRIPTIONS."/{$subscription['id']}/changes".($preview ? '/preview' : ''), $data);
    }

    private function member(array $permissions): User
    {
        $user = User::factory()->create();
        $role = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => Permissions::expand($permissions)]);
        $this->business->members()->create(['user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);

        return $user;
    }

    /** Its period $number's invoice (from 1). */
    private function invoiceOf(array $subscription, int $number): ?SalesDocument
    {
        return CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $subscription['id'])->where('kind', 'period')->where('sequence', $number - 1)->first()?->invoice()->with('lines')->first();
    }

    /** Each of its lines: [name, quantity, unit price, discount]. */
    private function linesOf(SalesDocument $document): array
    {
        $money = fn ($amount) => number_format((float) $amount, 2, '.', '');

        return $document->lines->map(fn ($line) => [$line->name, (string) (float) $line->quantity, $money($line->unit_price), $line->discount_value === null ? null : $money($line->discount_value)])->all();
    }

    /** Each adjustment: [kind, name, quantity, unit price, net]. */
    private function adjustments(array $quote): array
    {
        return array_map(fn (array $row) => [$row['kind'], $row['name'], (string) (float) $row['quantity'], $row['unit_price'], $row['net']], $quote['adjustments']);
    }

    public function test_a_change_today_is_shown_first_then_charged_at_once_and_credited_on_a_credit_note(): void
    {
        $sub = $this->subscribe($this->plan());
        $this->toMidJanuary('Billed 1 period.');

        $raise = ['lines' => [['plan_position' => 1, 'quantity' => '12']], 'addons' => [['plan_position' => 0, 'taken' => true]], 'effective' => 'now', 'note' => 'Four new starters'];

        // Shown first: 4 more seats and Priority Support for 16 of January's 31 days - each unit price prorated to the cent - invoiced at once.
        $preview = $this->change($sub, $raise, true)->assertOk()->json('data');
        $this->assertSame(['now', '2027-01-16', null], [$preview['effective'], $preview['effective_on'], $preview['not_prorated']]);
        $this->assertSame(['reference' => 'SUB-00001/1', 'ends_on' => '2027-01-31', 'days' => 16, 'of_days' => 31], $preview['period']);
        $this->assertSame([['charge', 'Cloud Seat', '4', '5.16', '20.64'], ['charge', 'Priority Support', '1', '15.48', '15.48']], $this->adjustments($preview));
        $this->assertSame(['36.12', '0.00', 'now', '250.00'], [$preview['charge_amount'], $preview['credit_amount'], $preview['charges'], $preview['amount']]);
        $this->assertSame([0, 0], [CustomerSubscriptionChange::count(), ActivityLog::query()->where('description', 'like', '%changes/preview%')->count()]);

        // Made: its lines changed at once, its charges on an invoice of their own, issued as its invoices are.
        $made = $this->change($sub, $raise)->assertOk()->assertJsonPath('message', 'Subscription SUB-00001 changed.')->json('data');
        $this->assertSame(['12.000', '250.00', ['Priority Support']], [$made['lines'][1]['quantity'], $made['amount'], array_column($made['addons'], 'item')]);
        $first = $made['changes'][0];
        $this->assertSame([1, 'applied', 'now', '2027-01-16', '36.12', '0.00', 'INV-00002', 'Four new starters', 16],
            [$first['number'], $first['status'], $first['effective'], $first['effective_on'], $first['charge_amount'], $first['credit_amount'], $first['invoice']['number'], $first['note'], $first['days']]);
        $this->assertSame('issued', $this->getJson(self::RECURRING)->json('data.0.invoice.status'));

        $own     = CustomerSubscriptionPeriod::query()->where('kind', 'change')->sole();
        $charged = $own->invoice()->with('lines')->first();
        $this->assertSame([['Cloud Seat', '4', '5.16', null], ['Priority Support', '1', '15.48', null]], $this->linesOf($charged));
        $this->assertSame("4 more: 16 of 31 days at USD 10.00 each monthly\nSUB-00001: change 1, 16 Jan 2027 to 31 Jan 2027", $charged->lines[0]->description);
        $this->assertNotNull($charged->lines[0]->customer_subscription_line_id);
        $this->assertSame('36.12', (string) $charged->grand_total);
        // Among its recurring invoices: SUB-00001/Change 1.
        $this->getJson(self::RECURRING)->assertOk()->assertJsonPath('data.0.kind', 'change')->assertJsonPath('data.0.number', 1)->assertJsonPath('data.0.invoice.number', 'INV-00002');

        // Lowered today: the seats fewer credited on a credit note of the period's own invoice, issued at once.
        $lowered = $this->change($sub, ['lines' => [['plan_position' => 1, 'quantity' => '6']], 'effective' => 'now'])->assertOk()->json('data');
        $second  = $lowered['changes'][0];
        $this->assertSame([2, '0.00', '30.96', 'CN-00001', null, '190.00'], [$second['number'], $second['charge_amount'], $second['credit_amount'], $second['credit_note']['number'], $second['invoice'], $lowered['amount']]);
        $note = SalesDocument::query()->where('type', DocumentType::CreditNote->value)->with('lines')->sole();
        $this->assertSame([['Cloud Seat', '6', '5.16', null]], $this->linesOf($note));
        $this->assertSame(['issued', $this->invoiceOf($sub, 1)->id, '30.96'], [$note->status->value, (int) $note->source_id, (string) $note->grand_total]);
        $this->assertStringContainsString("6 fewer: 16 of 31 days at USD 10.00 each monthly\nSUB-00001: change 2", $note->lines[0]->description);

        // An add-on taken during the period is not on the period's invoice: let go today, there is nothing there to credit.
        $this->change($sub, ['addons' => [['plan_position' => 0, 'taken' => false]], 'effective' => 'now'])->assertStatus(409)
            ->assertJsonPath('message', 'INV-00001 has no line of Priority Support for SUB-00001/1 to credit: credit it in Sales, or make the change at its next renewal.');

        // Without Process Credits and Refunds, lowering it today is refused - at its next renewal, nothing is credited.
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.edit']));
        $this->change($sub, ['lines' => [['plan_position' => 1, 'quantity' => '5']], 'effective' => 'now'], true)->assertStatus(409)
            ->assertJsonPath('message', 'Lowering it today credits the customer, which needs Process Credits and Refunds. Make the change at its next renewal instead.');
        $this->change($sub, ['lines' => [['plan_position' => 1, 'quantity' => '5']], 'effective' => 'renewal'], true)->assertOk()
            ->assertJsonPath('data.effective_on', '2027-02-01')->assertJsonPath('data.adjustments', [])->assertJsonPath('data.not_prorated', 'renewal');
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.view']));
        $this->change($sub, $raise, true)->assertForbidden();
        $this->change($sub, $raise)->assertForbidden();
        Sanctum::actingAs($this->user);

        $this->assertTrue(ActivityLog::query()->where('description', 'Changed subscription SUB-00001 (change 1): Cloud Seat 8 to 12, Priority Support taken - USD 36.12 charged at once')->exists());
        $this->assertTrue(ActivityLog::query()->where('description', 'Changed subscription SUB-00001 (change 2): Cloud Seat 12 to 6 - USD 30.96 credited')->exists());

        // A one-time add-on taken alone: charged in full at once, as its plan charges immediately.
        $once = $this->change($sub, ['addons' => [['plan_position' => 2, 'taken' => true]], 'effective' => 'now'])->assertOk()->json('data.changes.0');
        $this->assertSame(['100.00', 'INV-00003'], [$once['charge_amount'], $once['invoice']['number']]);
        $this->assertSame([['Migration', '1', '100.00', null]], $this->linesOf(CustomerSubscriptionPeriod::query()->where('kind', 'change')->orderByDesc('id')->first()->invoice()->with('lines')->first()));
    }

    public function test_added_to_the_next_invoice_charges_wait_for_its_next_period_and_are_billed_once(): void
    {
        $sub = $this->subscribe($this->plan(['proration' => 'next_invoice']));
        $this->toMidJanuary('Billed 1 period.');

        // 2 more seats for 16 of 31 days, and the Migration in full once its first invoice is made - waiting for its next invoice.
        $preview = $this->change($sub, ['lines' => [['plan_position' => 1, 'quantity' => '10']], 'addons' => [['plan_position' => 2, 'taken' => true]], 'effective' => 'now'], true)->assertOk()->json('data');
        $this->assertSame([['charge', 'Cloud Seat', '2', '5.16', '10.32'], ['once', 'Migration', '1', '100.00', '100.00']], $this->adjustments($preview));
        $this->assertSame(['next_invoice', '2027-02-01', '110.32'], [$preview['charges'], $preview['next_invoice_on'], $preview['charge_amount']]);

        $change = $this->change($sub, ['lines' => [['plan_position' => 1, 'quantity' => '10']], 'addons' => [['plan_position' => 2, 'taken' => true]], 'effective' => 'now'])->assertOk()->json('data.changes.0');
        $this->assertSame(['110.32', null], [$change['charge_amount'], $change['invoice']]);
        $this->assertSame(0, CustomerSubscriptionPeriod::query()->where('kind', 'change')->count());
        $this->assertTrue(ActivityLog::query()->where('description', 'Changed subscription SUB-00001 (change 1): Cloud Seat 8 to 10, Migration taken - USD 110.32 to its next invoice')->exists());

        // On 1 Feb its second period's invoice bills them, each a line of its own - the Migration once.
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 1 period.');
        $this->assertSame([['Support Hours', '2', '50.00', null], ['Cloud Seat', '10', '10.00', null], ['Cloud Seat', '2', '5.16', null], ['Migration', '1', '100.00', null]], $this->linesOf($this->invoiceOf($sub, 2)));
        $this->getJson(self::SUBSCRIPTIONS."/{$sub['id']}")->assertOk()->assertJsonPath('data.changes.0.invoice.number', 'INV-00002');

        // Voided and invoiced again: the same charges again. The next period bills its quantities alone.
        $voided = $this->invoiceOf($sub, 2);
        $this->postJson("/api/v1/sales/invoices/{$voided->id}/void", ['reason' => 'Wrong address'])->assertOk();
        $period = CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $sub['id'])->where('kind', 'period')->where('sequence', 1)->sole();
        $this->postJson(self::RECURRING."/{$period->id}/invoice-again")->assertCreated();
        $this->assertSame([['Support Hours', '2', '50.00', null], ['Cloud Seat', '10', '10.00', null], ['Cloud Seat', '2', '5.16', null], ['Migration', '1', '100.00', null]], $this->linesOf($this->invoiceOf($sub, 2)));
        $this->travelToDay('2027-03-01');
        $this->runSchedule('Billed 1 period.');
        $this->assertSame([['Support Hours', '2', '50.00', null], ['Cloud Seat', '10', '10.00', null]], $this->linesOf($this->invoiceOf($sub, 3)));
    }

    public function test_a_change_at_its_next_renewal_waits_one_at_a_time_and_is_made_as_that_period_starts(): void
    {
        $sub = $this->subscribe($this->plan());
        $this->toMidJanuary('Billed 1 period.');

        $lower = ['lines' => [['plan_position' => 1, 'quantity' => '3']], 'addons' => [['plan_position' => 1, 'taken' => true, 'quantity' => '20']], 'effective' => 'renewal', 'note' => 'Fewer seats from February'];

        // Scheduled: nothing changes or is billed until then.
        $scheduled = $this->change($sub, $lower)->assertOk()->assertJsonPath('message', 'Change 1 of SUB-00001 scheduled for its next renewal.')->json('data');
        $this->assertSame(['8.000', [], 'scheduled', 'renewal', '2027-02-01', '0.00', '0.00'],
            [$scheduled['lines'][1]['quantity'], $scheduled['addons'], $scheduled['changes'][0]['status'], $scheduled['changes'][0]['effective'], $scheduled['changes'][0]['effective_on'], $scheduled['changes'][0]['charge_amount'], $scheduled['changes'][0]['credit_amount']]);
        $this->assertSame('2027-02-01', $scheduled['schedule']['next_renewal']);

        // One at a time.
        $this->change($sub, $lower)->assertStatus(409)->assertJsonPath('message', 'SUB-00001 has change 1 waiting for 01 Feb 2027: cancel it first, to make another.');
        $this->change($sub, ['lines' => [['plan_position' => 1, 'quantity' => '9']], 'effective' => 'now'], true)->assertStatus(409);

        // Cancelled until then, and kept; then made again.
        $id        = $scheduled['changes'][0]['id'];
        $cancelled = $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/changes/{$id}/cancel")->assertOk()->assertJsonPath('message', 'Scheduled change cancelled.')->json('data.changes.0');
        $this->assertSame(['cancelled', $this->user->first_name.' '.$this->user->last_name], [$cancelled['status'], $cancelled['cancelled_by']]);
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/changes/{$id}/cancel")->assertStatus(409)->assertJsonPath('message', 'Change 1 is not waiting for its renewal: it was cancelled already.');
        $this->assertSame([2, 'scheduled'], [$this->change($sub, $lower)->assertOk()->json('data.changes.0.number'), CustomerSubscriptionChange::query()->where('number', 2)->value('status')]);

        // Not before its day.
        $this->travelToDay('2027-01-31');
        $this->runSchedule('Billed 0 periods.');
        $this->assertSame('8.000', (string) CustomerSubscription::query()->find($sub['id'])->lines[1]->quantity);

        // On 1 Feb: made as its period begins, that period billed as it then is.
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 1 period.');
        $this->assertSame([['Support Hours', '2', '50.00', null], ['Cloud Seat', '3', '10.00', null], ['Extra Storage', '20', '5.00', null]], $this->linesOf($this->invoiceOf($sub, 2)));
        $shown = $this->getJson(self::SUBSCRIPTIONS."/{$sub['id']}")->assertOk()->json('data');
        $this->assertSame(['applied', '3.000', ['Extra Storage'], '230.00'], [$shown['changes'][0]['status'], $shown['lines'][1]['quantity'], array_column($shown['addons'], 'item'), $shown['amount']]);
        $this->assertTrue(ActivityLog::query()->where('description', 'Made change 2 of subscription SUB-00001 as its period began on 01 Feb 2027')->exists());
        $this->assertTrue(ActivityLog::query()->where('description', 'Scheduled change 1 of subscription SUB-00001 for 01 Feb 2027: Cloud Seat 8 to 3, Extra Storage taken')->exists());
    }

    public function test_billed_in_arrears_a_change_waits_for_its_renewal_and_is_made_once_the_period_before_is_invoiced(): void
    {
        $sub = $this->subscribe($this->plan(['timing' => 'arrears']));
        $this->toMidJanuary('Billed 0 periods.');

        $this->change($sub, ['lines' => [['plan_position' => 1, 'quantity' => '12']], 'effective' => 'now'], true)->assertUnprocessable()
            ->assertJsonValidationErrors(['effective' => 'It is billed in arrears: its period is billed whole as it ends. Make the change at its next renewal.']);
        $this->change($sub, ['lines' => [['plan_position' => 1, 'quantity' => '12']], 'effective' => 'renewal'])->assertOk();

        // On 1 Feb January is billed as it was, then the change made.
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 1 period.');
        $this->assertSame([['Support Hours', '2', '50.00', null], ['Cloud Seat', '8', '10.00', null]], $this->linesOf($this->invoiceOf($sub, 1)));
        $this->assertSame(['applied', '12.000'], [CustomerSubscriptionChange::query()->sole()->status, (string) CustomerSubscription::query()->find($sub['id'])->lines[1]->quantity]);

        $this->travelToDay('2027-03-01');
        $this->runSchedule('Billed 1 period.');
        $this->assertSame([['Support Hours', '2', '50.00', null], ['Cloud Seat', '12', '10.00', null]], $this->linesOf($this->invoiceOf($sub, 2)));
    }

    public function test_combined_invoices_take_a_changes_charges_and_its_change_at_their_renewal(): void
    {
        $this->putJson('/api/v1/business-settings/subscriptions', ['subscription_prefix' => 'SUB-', 'default_interval_count' => 1, 'default_interval_unit' => 'month', 'default_timing' => 'advance', 'consolidate_invoices' => true])->assertOk();
        $waiting   = $this->subscribe($this->plan(['proration' => 'next_invoice']));
        $scheduled = $this->subscribe($this->plan(['code' => 'TWO']));
        $this->toMidJanuary('Billed 2 periods.');

        $this->change($waiting, ['lines' => [['plan_position' => 1, 'quantity' => '10']], 'effective' => 'now'])->assertOk();
        $this->change($scheduled, ['lines' => [['plan_position' => 1, 'quantity' => '2']], 'effective' => 'renewal'])->assertOk();

        // On 1 Feb, one invoice for both: the first's charges waiting for it, the second as its change leaves it.
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 2 periods.');
        $invoice = $this->invoiceOf($waiting, 2);
        $this->assertSame($invoice->id, $this->invoiceOf($scheduled, 2)->id);
        $this->assertSame([
            ['Support Hours', '2', '50.00', null], ['Cloud Seat', '10', '10.00', null], ['Cloud Seat', '2', '5.16', null],
            ['Support Hours', '2', '50.00', null], ['Cloud Seat', '2', '10.00', null],
        ], $this->linesOf($invoice));
        $this->assertSame(['applied', 'applied'], CustomerSubscriptionChange::query()->orderBy('id')->pluck('status')->all());
    }

    public function test_a_percentage_discount_comes_off_what_a_change_charges_and_credits_and_no_proration_bills_nothing(): void
    {
        $discounted = $this->subscribe($this->plan(), ['discount_type' => 'percent', 'discount_value' => '10']);
        $none       = $this->subscribe($this->plan(['code' => 'NON', 'proration' => 'none']));
        $this->toMidJanuary('Billed 2 periods.');

        // 4 more seats: $20.64 less its 10%, $2.06; 4 fewer again: credited alike. (Phase E3a) What it bills each period is kept after its discount: $220.00 less $22.00.
        $this->change($discounted, ['lines' => [['plan_position' => 1, 'quantity' => '12']], 'effective' => 'now'])->assertOk()->assertJsonPath('data.changes.0.charge_amount', '18.58')
            ->assertJsonPath('data.amount', '198.00')->assertJsonPath('data.discount_amount', '22.00');
        $this->assertSame([['Cloud Seat', '4', '5.16', '2.06']], $this->linesOf(CustomerSubscriptionPeriod::query()->where('kind', 'change')->sole()->invoice()->with('lines')->first()));
        $this->change($discounted, ['lines' => [['plan_position' => 1, 'quantity' => '8']], 'effective' => 'now'])->assertOk()->assertJsonPath('data.changes.0.credit_amount', '18.58');
        $this->assertSame([['Cloud Seat', '4', '5.16', '2.06']], $this->linesOf(SalesDocument::query()->where('type', DocumentType::CreditNote->value)->with('lines')->sole()));

        // No proration: made today, nothing billed for the rest of January - February bills it as it is.
        $preview = $this->change($none, ['lines' => [['plan_position' => 1, 'quantity' => '12']], 'effective' => 'now'], true)->assertOk()->json('data');
        $this->assertSame(['policy', [], null], [$preview['not_prorated'], $preview['adjustments'], $preview['charges']]);
        $this->change($none, ['lines' => [['plan_position' => 1, 'quantity' => '12']], 'effective' => 'now'])->assertOk()->assertJsonPath('data.lines.1.quantity', '12.000');
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 2 periods.');
        $this->assertSame([['Support Hours', '2', '50.00', null], ['Cloud Seat', '12', '10.00', null]], $this->linesOf($this->invoiceOf($none, 2)));
    }

    public function test_what_waits_for_its_next_renewal_and_what_is_refused(): void
    {
        $renewal = $this->subscribe($this->plan(['code' => 'REN', 'proration' => 'next_renewal']));
        $tiered  = $this->subscribe($this->plan(['code' => 'TIE', 'lines' => [
            ['item_id' => $this->items['support']->id, 'billing_model' => 'fixed', 'quantity' => '2', 'unit_price' => '50'],
            ['item_id' => $this->items['seat']->id, 'billing_model' => 'graduated', 'quantity' => '5', 'tiers' => [['up_to' => '10', 'unit_price' => '10'], ['up_to' => null, 'unit_price' => '8']]],
        ]]));
        $draft    = $this->subscribe($this->plan(['code' => 'DRA']), ['status' => 'draft']);
        $review   = $this->subscribe($this->plan(['code' => 'REV']), ['invoice_method' => 'draft']);
        $deleted  = $this->subscribe($this->plan(['code' => 'DEL']), ['invoice_method' => 'draft']);
        $trial    = $this->subscribe($this->plan(['code' => 'TRI']), ['trial_end_date' => '2027-01-31', 'anchor_date' => '2027-01-31']);
        $this->toMidJanuary('Billed 4 periods.');

        $more = ['lines' => [['plan_position' => 1, 'quantity' => '12']], 'effective' => 'now'];

        // At its next renewal alone: under Apply at the next renewal, and for a tiered line.
        $this->change($renewal, $more, true)->assertUnprocessable()->assertJsonValidationErrors(['effective' => 'Its plan applies a change at the next renewal. Make the change at its next renewal.']);
        $this->change($tiered, $more, true)->assertUnprocessable()->assertJsonValidationErrors(['effective' => 'A tiered line\'s tiers price a period whole. Make the change at its next renewal.']);
        // 12 by its tiers: 10 at $10.00 and 2 at $8.00.
        $this->change($tiered, [...$more, 'effective' => 'renewal'], true)->assertOk()->assertJsonPath('data.amount', '216.00')->assertJsonPath('data.lines.0', ['name' => 'Cloud Seat', 'from' => '8.000', 'to' => '12.000']);

        // Something must change, of what may: a line priced by quantity, one of its plan's add-ons, each once.
        $this->change($renewal, ['lines' => [['plan_position' => 1, 'quantity' => '8']], 'effective' => 'renewal'], true)->assertUnprocessable()->assertJsonValidationErrors(['lines' => 'Change a quantity, or take or let go of an add-on.']);
        $this->change($renewal, ['lines' => [['plan_position' => 0, 'quantity' => '3']], 'effective' => 'renewal'], true)->assertUnprocessable()->assertJsonValidationErrors(['lines.0.plan_position' => 'Its quantity is its plan\'s.']);
        $this->change($renewal, ['addons' => [['plan_position' => 9, 'taken' => true]], 'effective' => 'renewal'], true)->assertUnprocessable()->assertJsonValidationErrors(['addons.0.plan_position' => 'Choose one of its plan\'s add-ons.']);
        $this->change($renewal, ['addons' => [['plan_position' => 1, 'taken' => true]], 'effective' => 'renewal'], true)->assertUnprocessable()->assertJsonValidationErrors(['addons.0.quantity' => 'Enter how many it takes.']);
        $this->change($renewal, ['lines' => [['plan_position' => 1, 'quantity' => '0']], 'effective' => 'renewal'], true)->assertUnprocessable()->assertJsonValidationErrors(['lines.0.quantity']);

        // A draft is changed in its form.
        $this->change($draft, $more, true)->assertStatus(409)->assertJsonPath('message', 'SUB-00003 is a draft: change it in its form.');

        // Its period's invoice a draft for review: more is charged, less is not credited until it is issued.
        $this->change($review, $more, true)->assertOk()->assertJsonPath('data.charge_amount', '20.64');
        $this->change($review, ['lines' => [['plan_position' => 1, 'quantity' => '6']], 'effective' => 'now'], true)->assertStatus(409)
            ->assertJsonPath('message', 'SUB-00004/1\'s invoice is a draft for review: issue it in Sales first, or make the change at its next renewal.');

        // Its period's draft deleted: not invoiced, so nothing is prorated against it.
        $this->invoiceOf($deleted, 1)->delete();
        $this->change($deleted, $more, true)->assertStatus(409)->assertJsonPath('message', 'SUB-00005/1 is not invoiced: invoice it first, or make the change at its next renewal.');

        // In its trial: made at once, nothing prorated - nothing is billed until it ends.
        $this->change($trial, [...$more, 'effective' => 'renewal'], true)->assertUnprocessable()->assertJsonValidationErrors(['effective' => 'In its trial a change takes effect at once: nothing is billed until it ends.']);
        $made = $this->change($trial, $more)->assertOk()->json('data');
        $this->assertSame(['trialing', '12.000', '0.00', '0.00'], [$made['status'], $made['lines'][1]['quantity'], $made['changes'][0]['charge_amount'], $made['changes'][0]['credit_amount']]);
        $this->assertNull($made['schedule']['next_renewal']);
    }
}
