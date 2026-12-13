<?php

namespace Tests\Feature;

use App\Mail\RecordMail;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionChange;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\Item;
use App\Models\User\Location;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Services\Shared\BusinessCalendar;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 20 Phase E4c: how a renewal treats the price (section 20.21) - kept,
 * or the plan's current prices taken as a term renews: kept in a plan's
 * versions, taken by a subscription, chosen on its draft or changed under
 * Renew Subscriptions;
 *
 * - billed in advance, its next term's first period invoiced at them - on
 *   its own invoice or combined with others - its reminder and its term
 *   saying what it comes to;
 * - billed in arrears, its term turned first, then its first period;
 * - invoiced ahead, then; settled for that term once invoiced;
 * - not where the plan's current version changes more than its prices, nor
 *   for a term not renewed.
 */
class CustomerSubscriptionRenewalPricesTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const SUBSCRIPTIONS = '/api/v1/subscriptions/subscriptions';

    private const PLANS = '/api/v1/subscriptions/plans';

    private const SETTINGS = '/api/v1/business-settings/subscriptions';

    private const KEPT = [['Support Hours', '2', '50.00'], ['Cloud Seat', '8', '10.00']];

    private const CURRENT = [['Support Hours', '2', '50.00'], ['Cloud Seat', '8', '12.00']];

    private User $user;

    private Workspace $business;

    private Location $dhaka;

    private Contact $karim;

    private Contact $rahim;

    /** @var array<string, Item> */
    private array $items = [];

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
        $this->business->forceFill(['base_currency' => 'USD', 'date_format' => 'd M Y'])->save();
        $this->business->package()->associate(Package::where('key', 'premium')->sole())->save();

        $this->dhaka = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK']);
        $this->karim = $this->business->contacts()->create(['name' => 'Karim Rahman', 'role' => 'customer', 'email' => 'karim@example.test', 'customer_payment_terms' => 7]);
        $this->rahim = $this->business->contacts()->create(['name' => 'Rahim Uddin', 'role' => 'customer', 'email' => 'rahim@example.test', 'customer_payment_terms' => 7]);

        foreach ([['support', 'Support Hours', 'Hour', '50'], ['seat', 'Cloud Seat', 'Seat', '10'], ['training', 'Training', 'Hour', '80']] as [$key, $name, $unit, $price]) {
            $this->items[$key] = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => $name, 'unit' => $unit, 'sale_price' => $price]);
        }

        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();

        // 1 Jan 2027: its first period, January, invoiced as it starts.
        $this->travelToDay('2027-01-01');
    }

    /** Starter: 2 support hours at $50.00 and seats at $10.00 monthly in advance - a term of $periods months, renewed by itself, its price at renewal $price - as $fields say otherwise. */
    private function plan(?int $periods, string $price = 'current', array $fields = []): array
    {
        return $this->postJson(self::PLANS, [
            'code' => 'STA', 'name' => 'Starter', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active',
            'term_periods' => $periods, 'renewal' => 'automatic', 'renewal_price' => $price,
            'lines' => [
                ['item_id' => $this->items['support']->id, 'billing_model' => 'fixed', 'quantity' => '2', 'unit_price' => '50'],
                ['item_id' => $this->items['seat']->id, 'billing_model' => 'per_unit', 'quantity' => '5', 'unit_price' => '10'],
            ],
            ...$fields,
        ])->assertCreated()->json('data');
    }

    /** $plan as its form sends it back - its lines at $prices, where given. */
    private function formOf(array $plan, array $prices = []): array
    {
        return [
            ...Arr::only($plan, ['code', 'name', 'description', 'currency', 'interval_count', 'interval_unit', 'timing', 'payment_terms', 'notes']),
            'lines'  => array_map(fn (array $line, int $index) => [...Arr::only($line, ['id', 'item_id', 'description', 'billing_model', 'quantity', 'unit_price', 'discountable']), 'unit_price' => $prices[$index] ?? $line['unit_price']], $plan['lines'], array_keys($plan['lines'])),
            'addons' => [],
        ];
    }

    /** Its seats at $12.00 from now: version 2. */
    private function seatsAtTwelve(array $plan): void
    {
        $this->putJson(self::PLANS."/{$plan['id']}", $this->formOf($plan, [1 => '12']))->assertOk()->assertJsonPath('message', 'Plan "Starter" saved as version 2.');
    }

    /** $contact on $plan at Dhaka from today, anchored on it, 8 seats, activated at once and issued automatically - as $fields say otherwise. */
    private function subscribe(array $plan, array $fields = [], ?Contact $contact = null): array
    {
        $today = app(BusinessCalendar::class)->today($this->business)->toDateString();

        return $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => ($contact ?? $this->karim)->id, 'customer_plan_id' => $plan['id'], 'plan_version' => $plan['version'], 'location_id' => $this->dhaka->id,
            'start_date' => $today, 'anchor_date' => $today,
            'lines' => [['quantity' => null], ['quantity' => '8']], 'addons' => [],
            'invoice_method' => 'issue', 'status' => 'active', 'agreed' => true,
            ...$fields,
        ])->assertCreated()->json('data');
    }

    private function shown(array $subscription): array
    {
        return $this->getJson(self::SUBSCRIPTIONS."/{$subscription['id']}")->assertOk()->json('data');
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

    /** Its period $number's invoice lines (from 1): [name, quantity, unit price]. */
    private function linesOf(array $subscription, int $number): array
    {
        $invoice = CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $subscription['id'])->where('kind', 'period')->where('sequence', $number - 1)->sole()->invoice()->with('lines')->sole();

        return $invoice->lines->map(fn ($line) => [$line->name, (string) (float) $line->quantity, number_format((float) $line->unit_price, 2, '.', '')])->all();
    }

    private function logged(string $description): void
    {
        $this->assertTrue(ActivityLog::query()->where('description', $description)->exists(), "Not logged: {$description}");
    }

    public function test_a_plan_keeps_its_price_at_renewal_in_its_versions_and_a_subscription_takes_it_or_its_own(): void
    {
        $this->postJson(self::PLANS, ['renewal_price' => 'later'])->assertUnprocessable()->assertJsonValidationErrors(['renewal_price']);

        // Kept unless it says otherwise - in its versions, a change to it its next.
        $kept = $this->plan(3, 'keep');
        $this->assertSame('keep', $kept['renewal_price']);
        $this->putJson(self::PLANS."/{$kept['id']}", [...$this->formOf($kept), 'renewal_price' => 'current'])->assertOk()
            ->assertJsonPath('message', 'Plan "Starter" saved as version 2.')->assertJsonPath('data.renewal_price', 'current');
        $this->getJson(self::PLANS."/{$kept['id']}/versions/1")->assertOk()->assertJsonPath('data.renewal_price', 'keep');
        $this->getJson(self::PLANS."/{$kept['id']}/versions/2")->assertOk()->assertJsonPath('data.renewal_price', 'current');

        // With no term, none of its own.
        $open = $this->plan(null, 'current', ['code' => 'OPEN', 'name' => 'Open']);
        $this->assertSame('keep', $open['renewal_price']);

        // A subscription takes its version's - on its plan's current version, nothing to take; a draft chooses its own.
        $plan = $this->plan(3, 'current', ['code' => 'CUR', 'name' => 'Current']);
        $sub  = $this->subscribe($plan);
        $this->assertSame(['current', null], [$sub['renewal_price'], $sub['schedule']['term']['price']]);
        $this->assertSame('keep', $this->subscribe($plan, ['status' => 'draft', 'renewal_price' => 'keep'])['renewal_price']);
        $this->assertSame('keep', $this->subscribe($open, ['renewal_price' => 'current'])['renewal_price']);

        // Changed under Renew Subscriptions - alone, or with its renewal.
        $method = self::SUBSCRIPTIONS."/{$sub['id']}/renewal-method";
        $this->putJson($method, ['renewal' => 'automatic', 'renewal_price' => 'later'])->assertUnprocessable()
            ->assertJsonValidationErrors(['renewal_price' => 'Choose what it is billed at renewal.']);
        $this->putJson($method, ['renewal' => 'automatic', 'renewal_price' => 'current'])->assertUnprocessable()
            ->assertJsonValidationErrors(['renewal' => 'It is renewed so already.']);
        $this->putJson($method, ['renewal' => 'automatic', 'renewal_price' => 'keep'])->assertOk()
            ->assertJsonPath('message', "Subscription {$sub['number']} now keeps its price at renewal.")
            ->assertJsonPath('data.renewal_price', 'keep')
            ->assertJsonPath('data.history.0.note', "Price at Renewal: Take the Plan's Current Prices to Keep Its Price.");
        $this->logged("Changed the price at renewal of subscription {$sub['number']} from Take the Plan's Current Prices to Keep Its Price");
        $this->putJson($method, ['renewal' => 'manual', 'renewal_price' => 'current'])->assertOk()
            ->assertJsonPath('message', "Subscription {$sub['number']} now has Manual Renewal, and takes its plan's current prices at renewal.")
            ->assertJsonPath('data.history.0.note', "Automatic Renewal to Manual Renewal; Price at Renewal: Keep Its Price to Take the Plan's Current Prices.");
        $this->logged("Changed the renewal of subscription {$sub['number']} from Automatic Renewal to Manual Renewal, and its price at renewal from Keep Its Price to Take the Plan's Current Prices");

        // Its renewal alone, as before: its price at renewal stays.
        $this->putJson($method, ['renewal' => 'automatic'])->assertOk()
            ->assertJsonPath('message', "Subscription {$sub['number']} now has Automatic Renewal.")
            ->assertJsonPath('data.renewal_price', 'current');
    }

    public function test_billed_in_advance_its_next_term_takes_its_plans_current_prices_its_reminder_saying_so(): void
    {
        $plan = $this->plan(3);
        $sub  = $this->subscribe($plan);
        $kept = $this->subscribe($plan, ['renewal_price' => 'keep'], $this->rahim);
        $this->runSchedule('Billed 2 periods.');
        $this->seatsAtTwelve($plan);

        // Its term says what its next term bills; the one keeping its price, nothing.
        $this->assertSame(['on' => '2027-04-01', 'version' => 2, 'amount' => '196.00', 'why' => null], $this->shown($sub)['schedule']['term']['price']);
        $this->assertNull($this->shown($kept)['schedule']['term']['price']);

        // Reminded on 2 Mar, 30 days before: at the plan's current prices - or as it is.
        foreach (['2027-02-01' => 'Billed 2 periods.', '2027-03-01' => 'Billed 2 periods.', '2027-03-02' => 'Billed 0 periods.'] as $day => $output) {
            $this->travelToDay($day);
            $this->runSchedule($output);
        }
        Mail::assertQueued(RecordMail::class, fn (RecordMail $mail) => $mail->hasTo('karim@example.test')
            && str_contains($mail->body, "Your subscription {$sub['number']} to Starter renews on 01 Apr 2027 for another 3 months, billed USD 196.00 monthly, before tax - its plan's current prices, from USD 180.00. To stop it renewing, reply to this e-mail before then."));
        Mail::assertQueued(RecordMail::class, fn (RecordMail $mail) => $mail->hasTo('rahim@example.test')
            && str_contains($mail->body, 'renews on 01 Apr 2027 for another 3 months, billed USD 180.00 monthly, before tax. To stop it renewing'));

        // On 1 Apr: April - its next term's first period - invoiced at them, by a price change the schedule made.
        $this->travelToDay('2027-04-01');
        $this->runSchedule('Billed 2 periods.');
        $this->assertSame([self::KEPT, self::CURRENT, self::KEPT], [$this->linesOf($sub, 3), $this->linesOf($sub, 4), $this->linesOf($kept, 4)]);

        $shown  = $this->shown($sub);
        $change = $shown['changes'][0];
        $this->assertSame([2, '196.00', 2, null], [$shown['plan_version'], $shown['amount'], $shown['schedule']['term']['number'], $shown['schedule']['term']['price']]);
        $this->assertSame(['price', 'applied', 'renewal', '2027-04-01', '180.00', '196.00', "Its plan's current prices, taken as its term renews.", null, null],
            [$change['kind'], $change['status'], $change['effective'], $change['effective_on'], $change['from_amount'], $change['to_amount'], $change['note'], $change['made_by'], $change['notice']]);
        $this->assertContains('price_changed', array_column($shown['history'], 'event'));
        $this->logged("Subscription {$sub['number']} takes its plan's current prices as its term renews on 01 Apr 2027 (price change 1): Starter version 1 to 2, USD 180.00 to USD 196.00 each period");
        $this->logged("Moved subscription {$sub['number']} to the prices of Starter version 2 (price change 1) as its period began on 01 Apr 2027: USD 180.00 to USD 196.00 each period");
        $this->assertSame([1, '180.00', 2], [$this->shown($kept)['plan_version'], $this->shown($kept)['amount'], CustomerSubscription::find($kept['id'])->term_number]);
    }

    public function test_combined_on_one_invoice_each_takes_its_plans_current_prices_as_its_term_renews(): void
    {
        $this->putJson(self::SETTINGS, ['subscription_prefix' => 'SUB', 'default_interval_count' => 1, 'default_interval_unit' => 'month', 'default_timing' => 'advance', 'consolidate_invoices' => true])->assertOk();

        $plan  = $this->plan(2);
        $first = $this->subscribe($plan);
        $other = $this->subscribe($plan);
        $this->runSchedule('Billed 2 periods.');
        $this->seatsAtTwelve($plan);

        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 2 periods.');
        $this->assertSame([...self::KEPT, ...self::KEPT], $this->linesOf($first, 2));

        // On 1 Mar: both renewed on one invoice, at the plan's current prices.
        $this->travelToDay('2027-03-01');
        $this->runSchedule('Billed 2 periods.');
        $this->assertSame([...self::CURRENT, ...self::CURRENT], $this->linesOf($first, 3));
        $this->assertSame([[2, '196.00'], [2, '196.00']], [[$this->shown($first)['plan_version'], $this->shown($first)['amount']], [$this->shown($other)['plan_version'], $this->shown($other)['amount']]]);
        $this->logged("Subscription {$other['number']} takes its plan's current prices as its term renews on 01 Mar 2027 (price change 1): Starter version 1 to 2, USD 180.00 to USD 196.00 each period");
    }

    public function test_billed_in_arrears_its_next_terms_first_period_takes_them_as_it_begins_invoiced_as_it_ends(): void
    {
        $plan = $this->plan(2, 'current', ['timing' => 'arrears']);
        $sub  = $this->subscribe($plan);
        $this->runSchedule('Billed 0 periods.');
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 1 period.');
        $this->seatsAtTwelve($plan);
        $this->assertSame(['on' => '2027-03-01', 'version' => 2, 'amount' => '196.00', 'why' => null], $this->shown($sub)['schedule']['term']['price']);

        // On 1 Mar: February - its first term's last period - invoiced as it was; March, its second term's first, takes them as it begins.
        $this->travelToDay('2027-03-01');
        $this->runSchedule('Billed 1 period.');
        $this->assertSame(self::KEPT, $this->linesOf($sub, 2));
        $shown = $this->shown($sub);
        $this->assertSame([2, 2, '196.00', null, 'applied', '2027-03-01'], [$shown['schedule']['term']['number'], $shown['plan_version'], $shown['amount'], $shown['schedule']['term']['price'], $shown['changes'][0]['status'], $shown['changes'][0]['effective_on']]);

        // A version made after that day waits for its next renewal, on 1 May - never backdated.
        $this->putJson(self::PLANS."/{$plan['id']}", $this->formOf($this->getJson(self::PLANS."/{$plan['id']}")->json('data'), [1 => '15']))->assertOk()->assertJsonPath('message', 'Plan "Starter" saved as version 3.');
        $this->assertSame(['on' => '2027-05-01', 'version' => 3, 'amount' => '220.00', 'why' => null], $this->shown($sub)['schedule']['term']['price']);

        // On 1 Apr: March invoiced at version 2's.
        $this->travelToDay('2027-04-01');
        $this->runSchedule('Billed 1 period.');
        $this->assertSame([self::CURRENT, 2], [$this->linesOf($sub, 3), $this->shown($sub)['plan_version']]);
    }

    public function test_invoiced_ahead_its_next_terms_first_period_takes_them_then_and_its_price_at_renewal_is_settled(): void
    {
        $plan = $this->plan(2);
        $sub  = $this->subscribe($plan);
        $this->runSchedule('Billed 1 period.');
        $this->seatsAtTwelve($plan);

        // February, then March - its next term's first period - invoiced ahead: March at the plan's current prices.
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/invoice-now")->assertCreated();
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/invoice-now")->assertCreated();
        $this->assertSame([self::KEPT, self::CURRENT], [$this->linesOf($sub, 2), $this->linesOf($sub, 3)]);
        $this->assertSame([2, '196.00'], [$this->shown($sub)['plan_version'], $this->shown($sub)['amount']]);
        $this->logged("Subscription {$sub['number']} takes its plan's current prices as its term renews on 01 Mar 2027 (price change 1): Starter version 1 to 2, USD 180.00 to USD 196.00 each period");

        // Its next term invoiced: its price at renewal stays as it is for it.
        $this->putJson(self::SUBSCRIPTIONS."/{$sub['id']}/renewal-method", ['renewal' => 'automatic', 'renewal_price' => 'keep'])->assertStatus(409)
            ->assertJsonPath('message', 'Its next term is invoiced from 01 Mar 2027 already: it is billed as it was then. Void that invoice first.');
    }

    public function test_not_taken_where_its_plans_current_version_changes_more_than_its_prices_nor_for_a_term_not_renewed(): void
    {
        $plan    = $this->plan(2);
        $sub     = $this->subscribe($plan);
        $manual  = $this->subscribe($plan, ['renewal' => 'manual'], $this->rahim);
        $this->runSchedule('Billed 2 periods.');
        $this->seatsAtTwelve($plan);

        // Not renewed by hand: its reminder says what renewing it would bill; then it expires, nothing taken.
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 2 periods.');
        Mail::assertQueued(RecordMail::class, fn (RecordMail $mail) => $mail->hasTo('rahim@example.test')
            && str_contains($mail->body, 'ends on 28 Feb 2027, with its term, unless it is renewed. To renew it for another 2 months, billed USD 196.00 monthly, before tax - its plan\'s current prices, from USD 180.00, reply to this e-mail.'));

        // Version 3 changes a line's item, not only its price: it keeps its price, its term saying why.
        $form             = $this->formOf($this->getJson(self::PLANS."/{$plan['id']}")->assertOk()->json('data'));
        $form['lines'][0] = [...$form['lines'][0], 'item_id' => $this->items['training']->id];
        $this->putJson(self::PLANS."/{$plan['id']}", $form)->assertOk()->assertJsonPath('message', 'Plan "Starter" saved as version 3.');
        $this->assertSame(['on' => null, 'version' => null, 'amount' => null, 'why' => 'Version 3 changes its lines, not only their prices: it keeps version 1.'], $this->shown($sub)['schedule']['term']['price']);

        $this->travelToDay('2027-03-01');
        $this->runSchedule('Billed 1 period.');
        $this->assertSame([1, '180.00', 2], [$this->shown($sub)['plan_version'], $this->shown($sub)['amount'], CustomerSubscription::find($sub['id'])->term_number]);
        $this->assertSame(self::KEPT, $this->linesOf($sub, 3));
        $this->assertSame('expired', CustomerSubscription::find($manual['id'])->status);
        $this->assertSame(0, CustomerSubscriptionChange::query()->count());
    }
}
