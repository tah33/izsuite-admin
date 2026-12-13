<?php

namespace Tests\Feature;

use App\Mail\RecordMail;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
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
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 20 Phase E4a: a plan's new prices applied to its subscriptions on an
 * earlier version (section 20.19), under Manage Pricing - each moved to its
 * plan's current version as a billing period begins, nothing prorated, no
 * invoice issued changed:
 *
 * - at its next renewal: the first period beginning once its customer has
 *   had the days of notice the settings ask - e-mailed as it is scheduled;
 * - from a day chosen: the period beginning on or after it - no sooner;
 * - asked to accept it: Invoice Now waits for their answer; declined, it
 *   ends so; not accepted by its day, it lapses - billed at its price;
 * - not offered where its version changes more than its prices, nor while it
 *   is paused, to be cancelled or has a change waiting;
 * - each billing period kept with the plan version it was billed on.
 */
class CustomerSubscriptionPriceChangesTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const SUBSCRIPTIONS = '/api/v1/subscriptions/subscriptions';

    private const PLANS = '/api/v1/subscriptions/plans';

    private const SETTINGS = '/api/v1/business-settings/subscriptions';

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

        foreach ([['support', 'Support Hours', 'Hour', '50'], ['seat', 'Cloud Seat', 'Seat', '10'], ['priority', 'Priority Support', 'Month', '30'], ['storage', 'Extra Storage', 'GB', '5']] as [$key, $name, $unit, $price]) {
            $this->items[$key] = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => $name, 'unit' => $unit, 'sale_price' => $price]);
        }

        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();

        // 1 Jan 2027: its first period, January, invoiced as it starts.
        $this->travelToDay('2027-01-01');
    }

    /** Starter: 2 support hours at $50.00 and seats at $10.00 monthly in advance, Priority Support its add-on - as $fields say otherwise. */
    private function starter(array $fields = []): array
    {
        return $this->postJson(self::PLANS, [
            'code' => 'STA', 'name' => 'Starter', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active', 'proration' => 'immediate',
            'lines'  => [
                ['item_id' => $this->items['support']->id, 'billing_model' => 'fixed', 'quantity' => '2', 'unit_price' => '50'],
                ['item_id' => $this->items['seat']->id, 'billing_model' => 'per_unit', 'quantity' => '5', 'unit_price' => '10'],
            ],
            'addons' => [['item_id' => $this->items['priority']->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '30']],
            ...$fields,
        ])->assertCreated()->json('data');
    }

    /** $plan saved again - its lines at $60.00 an hour and $12.00 a seat - as $changes say otherwise: its next version. */
    private function reprice(array $plan, array $changes = []): array
    {
        $prices = ['60', '12'];

        return $this->putJson(self::PLANS."/{$plan['id']}", [
            ...Arr::only($plan, ['code', 'name', 'description', 'currency', 'interval_count', 'interval_unit', 'timing', 'payment_terms', 'notes']),
            'lines'  => array_map(fn (array $line, int $index) => [...$this->lineOf($line), 'unit_price' => $prices[$index] ?? $line['unit_price']], $plan['lines'], array_keys($plan['lines'])),
            'addons' => array_map(fn (array $line) => $this->lineOf($line), $plan['addons']),
            ...$changes,
        ])->assertOk()->json('data');
    }

    private function lineOf(array $line): array
    {
        return Arr::only($line, ['id', 'item_id', 'description', 'billing_model', 'quantity', 'unit_price', 'discountable']);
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

    /** Nadia, a customer with no e-mail address. */
    private function nadia(): Contact
    {
        return $this->business->contacts()->create(['name' => 'Nadia Islam', 'role' => 'customer', 'customer_payment_terms' => 7]);
    }

    /** $plan's new prices for $subscriptions as $data says - at their next renewal - or (preview) what that comes to. */
    private function priceChange(array $plan, array $subscriptions, array $data, bool $preview = false): TestResponse
    {
        return $this->postJson(self::PLANS."/{$plan['id']}/price-changes".($preview ? '/preview' : ''), [
            'subscription_ids' => array_column($subscriptions, 'id'), 'effective' => 'renewal', ...$data,
        ]);
    }

    private function answer(array $subscription, array $data): TestResponse
    {
        $change = CustomerSubscriptionChange::query()->where('customer_subscription_id', $subscription['id'])->latest('id')->first();

        return $this->postJson(self::SUBSCRIPTIONS."/{$subscription['id']}/changes/{$change->id}/answer", $data);
    }

    private function listOf(array $plan): array
    {
        return $this->getJson(self::PLANS."/{$plan['id']}/price-changes")->assertOk()->json('data');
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

    private function member(array $permissions): User
    {
        $user = User::factory()->create();
        $role = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => Permissions::expand($permissions)]);
        $this->business->members()->create(['user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);

        return $user;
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

    public function test_at_its_next_renewal_its_new_price_is_made_as_that_period_begins_its_customer_told(): void
    {
        $starter = $this->starter();
        $sub     = $this->subscribe($starter);
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-01-10');

        // Its new prices: version 2. Its subscription keeps version 1 till told.
        $starter = $this->reprice($starter);
        $this->assertSame(2, $starter['version']);

        // Listed with what it would come to: from 1 Mar - February begins before its 30 days' notice ends, on 9 Feb.
        $list = $this->listOf($starter);
        $this->assertSame(['currency' => 'USD', 'notice_days' => 30, 'earliest' => '2027-02-09'], Arr::except($list, 'subscriptions'));
        $this->assertSame([['id' => $sub['id'], 'number' => 'SUB-00001', 'customer' => 'Karim Rahman', 'plan_version' => 1, 'from_amount' => '180.00', 'amount' => '216.00', 'effective_on' => '2027-03-01', 'why' => null]], $list['subscriptions']);

        // Shown first: nothing kept, no one told.
        Mail::fake();
        $this->assertSame([
            'needs_answer' => false,
            'subscriptions' => [['id' => $sub['id'], 'number' => 'SUB-00001', 'customer' => 'Karim Rahman', 'from_amount' => '180.00', 'amount' => '216.00', 'effective_on' => '2027-03-01', 'has_email' => true]],
        ], $this->priceChange($starter, [$sub], [], true)->assertOk()->json('data'));
        $this->assertSame(0, CustomerSubscriptionChange::query()->count());
        Mail::assertNothingQueued();

        // Scheduled: its customer e-mailed, and its list says it waits.
        $this->priceChange($starter, [$sub], ['note' => 'Prices rise in March'])->assertOk()
            ->assertJsonPath('message', 'New price scheduled for SUB-00001.')
            ->assertJsonPath('data.subscriptions.0.why', 'Price change 1 waits for 01 Mar 2027: cancel it first, to make another.');
        Mail::assertQueued(RecordMail::class, fn (RecordMail $mail) => $mail->hasTo('karim@example.test')
            && $mail->mailSubject === 'The price of your subscription SUB-00001 changes from 01 Mar 2027'
            && str_contains($mail->body, 'changes from 01 Mar 2027: from USD 180.00 to USD 216.00 monthly, before tax. Invoices already issued do not change.')
            && str_contains($mail->body, 'there is nothing you need to do'));
        $this->logged('Scheduled a new price for subscription SUB-00001 from 01 Mar 2027 (price change 1): Starter version 1 to 2, USD 180.00 to USD 216.00 each period - its customer e-mailed');

        $change = $this->getJson(self::SUBSCRIPTIONS."/{$sub['id']}")->assertOk()->json('data.changes.0');
        $this->assertSame(['price', 'scheduled', 'renewal', '2027-03-01', 1, 2, 'upgrade', false, null, 'emailed', 'Prices rise in March'], [$change['kind'], $change['status'], $change['effective'], $change['effective_on'], $change['from_version'], $change['to_version'], $change['direction'], $change['needs_answer'], $change['answer'], $change['notice'], $change['note']]);

        // February billed at its old prices.
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 1 period.');
        $this->assertSame([['Support Hours', '2', '50.00'], ['Cloud Seat', '8', '10.00']], $this->linesOf($sub, 2));

        // 1 Mar: made as March begins - March billed at its new prices.
        $this->travelToDay('2027-03-01');
        $this->runSchedule('Billed 1 period.');
        $this->assertSame([['Support Hours', '2', '60.00'], ['Cloud Seat', '8', '12.00']], $this->linesOf($sub, 3));

        $shown = $this->getJson(self::SUBSCRIPTIONS."/{$sub['id']}")->assertOk()->json('data');
        $this->assertSame([2, ['id' => $starter['id'], 'code' => 'STA', 'name' => 'Starter', 'version' => 2], '216.00', 'applied'], [$shown['plan_version'], $shown['plan'], $shown['amount'], $shown['changes'][0]['status']]);
        $this->assertSame(['price_changed', '2027-03-01', 'Starter version 1 to version 2: USD 180.00 to USD 216.00 each period: Prices rise in March'], [$shown['history'][0]['event'], $shown['history'][0]['effective_on'], $shown['history'][0]['note']]);
        $this->logged('Moved subscription SUB-00001 to the prices of Starter version 2 (price change 1) as its period began on 01 Mar 2027: USD 180.00 to USD 216.00 each period');

        // Each period kept with the version it was billed on; no invoice issued changed.
        $invoices = $this->getJson(self::SUBSCRIPTIONS."/{$sub['id']}/invoices")->assertOk()->json('data');
        $this->assertSame([[3, ['name' => 'Starter', 'version' => 2]], [2, ['name' => 'Starter', 'version' => 1]], [1, ['name' => 'Starter', 'version' => 1]]], array_map(fn (array $row) => [$row['number'], $row['plan']], $invoices));
        $this->assertSame([['Support Hours', '2', '50.00'], ['Cloud Seat', '8', '10.00']], $this->linesOf($sub, 1));
        $this->assertSame([], $this->listOf($starter)['subscriptions']);
    }

    public function test_from_a_day_chosen_asked_to_accept_it_its_period_is_invoiced_once_they_answer(): void
    {
        $starter = $this->starter();
        $sub     = $this->subscribe($starter);
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-01-10');
        $starter = $this->reprice($starter);
        Mail::fake();

        // Told 10 days ahead at least, as the settings now say.
        $settings = ['subscription_prefix' => 'SUB-', 'default_interval_count' => 1, 'default_interval_unit' => 'month', 'default_timing' => 'advance'];
        $this->putJson(self::SETTINGS, [...$settings, 'price_change_notice_days' => 366])->assertUnprocessable()->assertJsonValidationErrors(['price_change_notice_days' => 'Enter whole days, from 0 to 365.']);
        $this->putJson(self::SETTINGS, [...$settings, 'price_change_notice_days' => 10])->assertOk()->assertJsonPath('data.price_change_notice_days', 10);

        // Its day: no sooner than 20 Jan, and within a year.
        $this->priceChange($starter, [$sub], ['effective' => 'date'], true)->assertUnprocessable()->assertJsonValidationErrors(['effective_on' => 'Choose the day the new price applies from.']);
        $this->priceChange($starter, [$sub], ['effective' => 'date', 'effective_on' => '2027-01-15'], true)->assertUnprocessable()
            ->assertJsonValidationErrors(['effective_on' => 'Choose a day from 20 Jan 2027: a new price is told 10 days ahead at least (Settings → Customer Subscriptions).']);
        $this->priceChange($starter, [$sub], ['effective' => 'date', 'effective_on' => '2028-01-11'], true)->assertUnprocessable()
            ->assertJsonValidationErrors(['effective_on' => 'Choose a day within a year, by 10 Jan 2028.']);

        // From 25 Jan: the period beginning on or after it - February. Its customer asked to accept it.
        $data    = ['effective' => 'date', 'effective_on' => '2027-01-25', 'needs_answer' => true];
        $preview = $this->priceChange($starter, [$sub], $data, true)->assertOk()->json('data');
        $this->assertSame([true, '2027-02-01'], [$preview['needs_answer'], $preview['subscriptions'][0]['effective_on']]);
        $this->priceChange($starter, [$sub], $data)->assertOk();
        Mail::assertQueued(RecordMail::class, fn (RecordMail $mail) => str_contains($mail->body, 'We ask you to accept it first: please reply to this e-mail to say whether you do. Unless you accept it by 01 Feb 2027, your subscription goes on at its present price.'));
        $this->logged('Scheduled a new price for subscription SUB-00001 from 01 Feb 2027 (price change 1): Starter version 1 to 2, USD 180.00 to USD 216.00 each period, its customer asked to accept it - e-mailed');

        // February is not invoiced ahead of their answer.
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/invoice-now")->assertStatus(409)
            ->assertJsonPath('message', "SUB-00001's new price from 01 Feb 2027 waits for its customer's answer: its period from 01 Feb 2027 is invoiced once they answer, or on its day.");

        // Accepted: recorded with how - once.
        $change = $this->answer($sub, ['answer' => 'accepted', 'how' => ' By e-mail on 12 Jan '])->assertOk()
            ->assertJsonPath('message', 'Accepted: the new price applies from its day.')->json('data.changes.0');
        $this->assertSame(['scheduled', true, 'accepted', 'By e-mail on 12 Jan', trim("{$this->user->first_name} {$this->user->last_name}")], [$change['status'], $change['needs_answer'], $change['answer'], $change['answer_how'], $change['answered_by']]);
        $this->logged('Recorded that the customer of subscription SUB-00001 accepted its new price (price change 1), from 01 Feb 2027: By e-mail on 12 Jan');
        $this->answer($sub, ['answer' => 'declined'])->assertStatus(409)->assertJsonPath('message', "Its customer's answer to price change 1 is recorded already: accepted.");
        $this->answer($sub, ['answer' => 'maybe'])->assertUnprocessable()->assertJsonValidationErrors(['answer']);

        // Then February invoiced at once, at its new prices.
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/invoice-now")->assertSuccessful();
        $this->assertSame([['Support Hours', '2', '60.00'], ['Cloud Seat', '8', '12.00']], $this->linesOf($sub, 2));
        $this->assertSame('applied', CustomerSubscriptionChange::query()->sole()->status);
    }

    public function test_declined_it_ends_so_and_not_accepted_by_its_day_it_lapses(): void
    {
        $starter = $this->starter();
        $karim   = $this->subscribe($starter);
        $nadia   = $this->subscribe($starter, [], $this->nadia());
        $this->runSchedule('Billed 2 periods.');
        $starter = $this->reprice($starter);
        Mail::fake();

        // From 1 Feb, each asked to accept it: Karim e-mailed; Nadia has no address - told otherwise, as its review says.
        $preview = $this->priceChange($starter, [$karim, $nadia], ['needs_answer' => true], true)->assertOk()->json('data.subscriptions');
        $this->assertSame([true, false], array_column($preview, 'has_email'));
        $this->priceChange($starter, [$karim, $nadia], ['needs_answer' => true])->assertOk()->assertJsonPath('message', 'New price scheduled for 2 subscriptions.');
        Mail::assertQueued(RecordMail::class, 1);
        $this->logged('Scheduled a new price for subscription SUB-00002 from 01 Feb 2027 (price change 1): Starter version 1 to 2, USD 180.00 to USD 216.00 each period, its customer asked to accept it - not e-mailed: they have no e-mail address');
        $this->assertSame(['emailed', 'no_email'], CustomerSubscriptionChange::query()->orderBy('customer_subscription_id')->pluck('notice')->all());

        // Karim declines: it ends so - not cancelled, nor answered, again.
        $declined = $this->answer($karim, ['answer' => 'declined', 'how' => 'By phone'])->assertOk()->assertJsonPath('message', 'Declined: it keeps its price.')->json('data');
        $this->assertSame(['declined', 'declined', 1], [$declined['changes'][0]['status'], $declined['changes'][0]['answer'], $declined['plan_version']]);
        $this->logged('Recorded that the customer of subscription SUB-00001 declined its new price (price change 1): By phone - it keeps its price');
        $changeId = CustomerSubscriptionChange::query()->where('customer_subscription_id', $karim['id'])->sole()->id;
        $this->postJson(self::SUBSCRIPTIONS."/{$karim['id']}/changes/{$changeId}/cancel")->assertStatus(409)->assertJsonPath('message', 'Change 1 is not waiting for its day: it was declined already.');
        $this->answer($karim, ['answer' => 'accepted'])->assertStatus(409)->assertJsonPath('message', "Its customer's answer to price change 1 is recorded already: declined.");

        // 1 Feb: Nadia had not accepted it - it lapses. Both billed at their old prices.
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 2 periods.');
        $this->assertSame([['Support Hours', '2', '50.00'], ['Cloud Seat', '8', '10.00']], $this->linesOf($karim, 2));
        $this->assertSame([['Support Hours', '2', '50.00'], ['Cloud Seat', '8', '10.00']], $this->linesOf($nadia, 2));
        $this->assertSame(['declined', 'lapsed'], CustomerSubscriptionChange::query()->orderBy('customer_subscription_id')->pluck('status')->all());
        $this->logged('The new price of subscription SUB-00002 (price change 1) lapsed: its customer had not accepted it by 01 Feb 2027');
        $this->answer($nadia, ['answer' => 'accepted'])->assertStatus(409)->assertJsonPath('message', 'Price change 1 is not waiting for its day: it lapsed already.');

        // Both on version 1 still: offered again, from April - March begins before 30 days' notice ends.
        $this->assertSame([['SUB-00001', 1, '2027-04-01', null], ['SUB-00002', 1, '2027-04-01', null]], array_map(fn (array $row) => [$row['number'], $row['plan_version'], $row['effective_on'], $row['why']], $this->listOf($starter)['subscriptions']));
    }

    public function test_in_its_trial_its_new_price_is_made_as_its_first_period_begins(): void
    {
        $starter = $this->starter();
        $sub     = $this->subscribe($starter, ['trial_end_date' => '2027-02-15', 'anchor_date' => '2027-02-15']);
        $this->travelToDay('2027-01-10');
        $starter = $this->reprice($starter);

        $row = $this->listOf($starter)['subscriptions'][0];
        $this->assertSame(['2027-02-15', null], [$row['effective_on'], $row['why']]);
        $this->priceChange($starter, [$sub], [])->assertOk();

        $this->travelToDay('2027-02-15');
        $this->runSchedule('Billed 1 period.');
        $this->assertSame([['Support Hours', '2', '60.00'], ['Cloud Seat', '8', '12.00']], $this->linesOf($sub, 1));
    }

    public function test_a_version_changing_more_than_its_prices_is_not_offered_nor_one_paused_or_to_be_cancelled(): void
    {
        $starter   = $this->starter();
        $other     = $this->starter(['code' => 'STB', 'name' => 'Starter B']);
        $sub       = $this->subscribe($starter);
        $paused    = $this->subscribe($starter, [], $this->nadia());
        $leaving   = $this->subscribe($starter);
        $billed    = $this->subscribe($other);
        $this->runSchedule('Billed 4 periods.');
        $this->travelToDay('2027-01-10');

        $this->postJson(self::SUBSCRIPTIONS."/{$paused['id']}/pause", ['reason' => 'Customer travelling', 'billing' => 'stop', 'access' => 'keep', 'resumes_on' => null])->assertSuccessful();
        $cancelsOn = $this->postJson(self::SUBSCRIPTIONS."/{$leaving['id']}/cancellation", ['when' => 'period_end', 'reason' => 'Chose another provider', 'requested_by' => 'customer'])->assertSuccessful()->json('data.cancels_on');

        // Starter's version 2 adds a line of its own; Starter B's is billed quarterly.
        $line    = fn (array $plan) => array_map(fn (array $line) => $this->lineOf($line), $plan['lines']);
        $starter = $this->reprice($starter, ['lines' => [...$line($starter), ['item_id' => $this->items['storage']->id, 'billing_model' => 'per_unit', 'quantity' => '10', 'unit_price' => '5']]]);
        $other   = $this->reprice($other, ['interval_count' => 3]);

        $this->assertSame([
            ['SUB-00001', null, 'Version 2 changes its lines, not only their prices: it keeps version 1.'],
            ['SUB-00002', null, 'It is paused: resume it first.'],
            ['SUB-00003', null, 'It is to be cancelled on '.date('d M Y', strtotime($cancelsOn)).': keep it first.'],
        ], array_map(fn (array $row) => [$row['number'], $row['amount'], $row['why']], $this->listOf($starter)['subscriptions']));
        $this->assertSame('Version 2 is billed quarterly in advance, not as it is: more than its price changes. It keeps version 1.', $this->listOf($other)['subscriptions'][0]['why']);

        // Nor made: refused with why - nor for a subscription on another plan, or on its version already.
        $this->priceChange($starter, [$sub], [], true)->assertStatus(409)->assertJsonPath('message', 'SUB-00001: Version 2 changes its lines, not only their prices: it keeps version 1.');
        $this->priceChange($other, [$billed], [])->assertStatus(409)->assertJsonPath('message', 'SUB-00004: Version 2 is billed quarterly in advance, not as it is: more than its price changes. It keeps version 1.');
        $this->priceChange($starter, [$billed], [])->assertUnprocessable()->assertJsonValidationErrors(['subscription_ids' => 'Choose subscriptions on Starter: one of them is not, or is no longer active. Open its list again.']);
        $this->priceChange($starter, [], [])->assertUnprocessable()->assertJsonValidationErrors(['subscription_ids' => 'Choose the subscriptions that take the new price.']);
        $newer = $this->subscribe($starter, ['lines' => [['quantity' => null], ['quantity' => '8'], ['quantity' => '10']]]);
        $this->priceChange($starter, [$newer], [])->assertStatus(409)->assertJsonPath('message', 'SUB-00005: It is on version 2 already.');
        $this->assertSame(0, CustomerSubscriptionChange::query()->count());
    }

    public function test_its_new_prices_are_applied_answered_and_cancelled_under_manage_pricing(): void
    {
        $starter = $this->starter();
        $sub     = $this->subscribe($starter);
        $starter = $this->reprice($starter);

        // Managing plans and editing subscriptions is not enough.
        Sanctum::actingAs($this->member(['subscriptions.plans.manage', 'subscriptions.subscriptions.edit']));
        $this->getJson(self::PLANS."/{$starter['id']}/price-changes")->assertForbidden();
        $this->priceChange($starter, [$sub], [], true)->assertForbidden();
        $this->priceChange($starter, [$sub], [])->assertForbidden();

        // Manage Pricing is.
        Sanctum::actingAs($this->member(['subscriptions.plans.pricing']));
        $this->assertCount(1, $this->listOf($starter)['subscriptions']);
        $this->priceChange($starter, [$sub], ['needs_answer' => true])->assertOk();

        // Its waiting price change answered, or cancelled, under it alone.
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.edit', 'subscriptions.subscriptions.change_plan']));
        $this->answer($sub, ['answer' => 'accepted'])->assertForbidden();
        $changeId = CustomerSubscriptionChange::query()->sole()->id;
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/changes/{$changeId}/cancel")->assertForbidden()->assertJsonPath('message', 'Your role does not allow this.');

        Sanctum::actingAs($this->member(['subscriptions.plans.pricing']));
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/changes/{$changeId}/cancel")->assertOk()->assertJsonPath('message', 'Scheduled change cancelled.')->assertJsonPath('data.changes.0.status', 'cancelled');
        $this->logged('Cancelled price change 1 (to version 2 of Starter) of subscription SUB-00001, which was to take effect on 01 Feb 2027');
        $this->answer($sub, ['answer' => 'accepted'])->assertStatus(409)->assertJsonPath('message', 'Price change 1 is not waiting for its day: it was cancelled already.');
    }
}
