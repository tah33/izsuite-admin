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
use App\Models\User\WorkspaceMember;
use App\Services\Shared\BusinessCalendar;
use App\Support\Permissions;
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
 * Doc 20 Phase E4b: a subscription's term and its renewal (section 20.21) -
 * kept in its plan's versions, taken by a subscription, its renewal chosen
 * on its draft:
 *
 * - Automatic Renewal: the next term begins by itself, its customer
 *   reminded first;
 * - Manual Renewal: confirmed under Renew Subscriptions - with the
 *   customer's confirmation where the settings ask for it - or withdrawn,
 *   else it expires as its term ends;
 * - Fixed-Term Expiry: in arrears, its last period invoiced, then expired;
 * - nothing billed, changed or cancelled after a term not renewed; its
 *   renewal changed, a change waiting for that day cancelled as it expires.
 */
class CustomerSubscriptionRenewalsTest extends TestCase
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

        foreach ([['support', 'Support Hours', 'Hour', '50'], ['seat', 'Cloud Seat', 'Seat', '10']] as [$key, $name, $unit, $price]) {
            $this->items[$key] = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => $name, 'unit' => $unit, 'sale_price' => $price]);
        }

        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();

        // 1 Jan 2027: its first period, January, invoiced as it starts.
        $this->travelToDay('2027-01-01');
    }

    /** Starter: 2 support hours at $50.00 and seats at $10.00 monthly in advance - a term of $periods months, renewed as $renewal says - as $fields say otherwise. */
    private function planBody(?int $periods, string $renewal = 'automatic', array $fields = []): array
    {
        return [
            'code' => 'STA', 'name' => 'Starter', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active',
            'term_periods' => $periods, 'renewal' => $renewal,
            'lines' => [
                ['item_id' => $this->items['support']->id, 'billing_model' => 'fixed', 'quantity' => '2', 'unit_price' => '50'],
                ['item_id' => $this->items['seat']->id, 'billing_model' => 'per_unit', 'quantity' => '5', 'unit_price' => '10'],
            ],
            ...$fields,
        ];
    }

    private function plan(?int $periods, string $renewal = 'automatic', array $fields = []): array
    {
        return $this->postJson(self::PLANS, $this->planBody($periods, $renewal, $fields))->assertCreated()->json('data');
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

    private function member(array $permissions): User
    {
        $user = User::factory()->create();
        $role = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => Permissions::expand($permissions)]);
        $this->business->members()->create(['user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);

        return $user;
    }

    private function periodsBilled(array $subscription): int
    {
        return CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $subscription['id'])->where('kind', 'period')->where('status', 'invoiced')->count();
    }

    private function logged(string $description): void
    {
        $this->assertTrue(ActivityLog::query()->where('description', $description)->exists(), "Not logged: {$description}");
    }

    public function test_a_plan_keeps_its_term_and_renewal_in_its_versions_and_a_subscription_takes_them(): void
    {
        // A term of one billing period at least; renewed one of three ways.
        $this->postJson(self::PLANS, $this->planBody(0, 'yearly'))->assertUnprocessable()
            ->assertJsonValidationErrors(['term_periods' => 'A term is one billing period at least - or leave it empty for none.', 'renewal']);

        $plan = $this->plan(3, 'manual');
        $this->assertSame([3, 'manual'], [$plan['term_periods'], $plan['renewal']]);
        $this->getJson(self::PLANS."/{$plan['id']}/versions/1")->assertOk()->assertJsonPath('data.term_periods', 3)->assertJsonPath('data.renewal', 'manual');

        // Saved as it is: its term kept, no new version. Its term changed: its next.
        $this->putJson(self::PLANS."/{$plan['id']}", $this->formOf($plan))->assertOk()->assertJsonPath('data.version', 1)->assertJsonPath('data.term_periods', 3);
        $plan = $this->putJson(self::PLANS."/{$plan['id']}", [...$this->formOf($plan), 'term_periods' => 6])->assertOk()
            ->assertJsonPath('message', 'Plan "Starter" saved as version 2.')->json('data');

        // With no term, it runs until it is cancelled - no renewal of its own.
        $open = $this->plan(null, 'manual', ['code' => 'OPEN', 'name' => 'Open']);
        $this->assertSame([null, 'automatic'], [$open['term_periods'], $open['renewal']]);

        // A subscription takes its version's term and renewal: six months from its anchor.
        $sub = $this->subscribe($plan);
        $this->assertSame([6, 'manual'], [$sub['term_periods'], $sub['renewal']]);
        $this->assertSame([
            'label' => '6 months', 'number' => 1, 'starts_on' => '2027-01-01', 'ends_on' => '2027-06-30', 'renews_on' => '2027-07-01',
            'renews' => false, 'price' => null, 'renewed' => null, 'notice' => null, 'needs_confirmation' => false,
        ], $sub['schedule']['term']);

        // A draft chooses its own; on a plan with no term, none.
        $draft = $this->subscribe($plan, ['status' => 'draft', 'renewal' => 'fixed_term']);
        $this->assertSame('fixed_term', $draft['renewal']);
        $plain = $this->subscribe($open, ['renewal' => 'manual']);
        $this->assertSame([null, 'automatic', null], [$plain['term_periods'], $plain['renewal'], $plain['schedule']['term']]);

        $this->postJson(self::SUBSCRIPTIONS."/{$plain['id']}/renewal")->assertStatus(409)->assertJsonPath('message', "{$plain['number']} has no term: it runs until it is cancelled.");
        $this->postJson(self::SUBSCRIPTIONS."/{$draft['id']}/renewal")->assertStatus(409)->assertJsonPath('message', "{$draft['number']} is a draft: choose its renewal on its form.");
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/renewal-method", ['renewal' => 'weekly'])->assertStatus(405);
        $this->putJson(self::SUBSCRIPTIONS."/{$sub['id']}/renewal-method", ['renewal' => 'weekly'])->assertUnprocessable()->assertJsonValidationErrors(['renewal' => 'Choose how it is renewed.']);
    }

    public function test_automatic_renewal_begins_the_next_term_by_itself_its_customer_reminded_first(): void
    {
        $sub = $this->subscribe($this->plan(3));
        $this->runSchedule('Billed 1 period.');
        $this->assertSame('2027-04-01', CustomerSubscription::find($sub['id'])->renews_on->toDateString());

        // Reminded 30 days before it renews on 1 Apr - on 2 Mar, once.
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-03-01');
        $this->runSchedule('Billed 1 period.');
        Mail::assertNothingQueued();
        $this->travelToDay('2027-03-02');
        $this->runSchedule('Billed 0 periods.');
        $this->runSchedule('Billed 0 periods.');
        Mail::assertQueued(RecordMail::class, 1);
        Mail::assertQueued(RecordMail::class, fn (RecordMail $mail) => $mail->hasTo('karim@example.test')
            && $mail->mailSubject === "Your subscription {$sub['number']} renews on 01 Apr 2027"
            && str_contains($mail->body, "Your subscription {$sub['number']} to Starter renews on 01 Apr 2027 for another 3 months, billed USD 180.00 monthly, before tax. To stop it renewing, reply to this e-mail before then."));
        $this->assertSame('emailed', $this->shown($sub)['schedule']['term']['notice']['status']);
        $this->logged("E-mailed Karim Rahman that subscription {$sub['number']} renews on 01 Apr 2027");

        // On 1 Apr: April invoiced - its next term's first period - and its second term begun.
        $this->travelToDay('2027-04-01');
        $this->runSchedule('Billed 1 period.');
        $shown = $this->shown($sub);
        $term  = $shown['schedule']['term'];
        $this->assertSame([2, '2027-04-01', '2027-06-30', '2027-07-01', true, null], [$term['number'], $term['starts_on'], $term['ends_on'], $term['renews_on'], $term['renews'], $term['notice']]);
        $this->assertSame(['renewed', '2027-04-01', 'Term 2, 3 months from 01 Apr 2027, renewed by itself.'], [$shown['history'][0]['event'], $shown['history'][0]['effective_on'], $shown['history'][0]['note']]);
        $this->assertSame([4, '2027-07-01'], [$this->periodsBilled($sub), CustomerSubscription::find($sub['id'])->renews_on->toDateString()]);
        $this->logged("Renewed subscription {$sub['number']} for another 3 months from 01 Apr 2027 (term 2), by itself");
    }

    public function test_a_manual_renewal_is_confirmed_by_someone_allowed_else_it_expires_as_its_term_ends(): void
    {
        $plan = $this->plan(2, 'manual');
        $sub  = $this->subscribe($plan);
        $this->runSchedule('Billed 1 period.');

        // Reminded on 30 Jan that it ends with its term on 28 Feb.
        $this->travelToDay('2027-01-30');
        $this->runSchedule('Billed 0 periods.');
        Mail::assertQueued(RecordMail::class, fn (RecordMail $mail) => $mail->mailSubject === "Your subscription {$sub['number']} ends on 28 Feb 2027"
            && str_contains($mail->body, 'ends on 28 Feb 2027, with its term, unless it is renewed. To renew it for another 2 months, reply to this e-mail.'));

        // February invoiced; March comes after its term - not invoiced, even by hand.
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 1 period.');
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/invoice-now")->assertStatus(409)
            ->assertJsonPath('message', "{$sub['number']}'s term ends on 28 Feb 2027 and it is not renewed: nothing after it is invoiced.");

        // Nor cancelled after it, nor changed at a renewal after it, nor its plan's new prices applied after it.
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/cancellation", ['when' => 'date', 'date' => '2027-03-15', 'reason' => 'Moving away', 'requested_by' => 'customer'])
            ->assertUnprocessable()->assertJsonValidationErrors(['date' => 'Choose a day by 01 Mar 2027, as its term ends.']);
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/changes", ['lines' => [['plan_position' => 1, 'quantity' => '9']], 'effective' => 'renewal'])
            ->assertUnprocessable()->assertJsonValidationErrors(['effective' => 'Its term ends on 28 Feb 2027 and it is not renewed: make the change now, or renew it first.']);
        $this->putJson(self::PLANS."/{$plan['id']}", $this->formOf($plan, ['60', '12']))->assertOk()->assertJsonPath('data.version', 2);
        $this->getJson(self::PLANS."/{$plan['id']}/price-changes")->assertOk()
            ->assertJsonPath('data.subscriptions.0.why', 'Its term ends on 28 Feb 2027 and it is not renewed: it keeps version 1.');

        // Renewed under Renew Subscriptions only.
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.edit']));
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/renewal")->assertForbidden();
        $renewer = $this->member(['subscriptions.subscriptions.renew']);
        $name    = trim("{$renewer->first_name} {$renewer->last_name}");
        Sanctum::actingAs($renewer);

        $renewed = $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/renewal")->assertOk()
            ->assertJsonPath('message', "Subscription {$sub['number']}'s next term is confirmed.")
            ->assertJsonPath('data.schedule.term.renews', true)
            ->json('data');
        $this->assertSame([$name, null], [$renewed['schedule']['term']['renewed']['by'], $renewed['schedule']['term']['renewed']['confirmation']]);
        $this->assertSame(['renewal_confirmed', '2027-03-01', 'Term 2, 2 months from 01 Mar 2027.'], [$renewed['history'][0]['event'], $renewed['history'][0]['effective_on'], $renewed['history'][0]['note']]);
        $this->logged("Confirmed the renewal of subscription {$sub['number']}: term 2, 2 months from 01 Mar 2027");
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/renewal")->assertStatus(409)->assertJsonPath('message', "{$sub['number']}'s next term is confirmed already.");

        // Withdrawn: it ends with its term again.
        $this->deleteJson(self::SUBSCRIPTIONS."/{$sub['id']}/renewal")->assertOk()
            ->assertJsonPath('message', "Subscription {$sub['number']}'s renewal is withdrawn.")
            ->assertJsonPath('data.schedule.term.renews', false)
            ->assertJsonPath('data.schedule.term.renewed', null)
            ->assertJsonPath('data.history.0.note', 'It ends on 28 Feb 2027, with its term.');
        $this->deleteJson(self::SUBSCRIPTIONS."/{$sub['id']}/renewal")->assertStatus(409)->assertJsonPath('message', "{$sub['number']}'s next term is not confirmed.");

        // Where the settings ask for it: the customer's confirmation, and how they gave it.
        Sanctum::actingAs($this->user);
        $this->putJson(self::SETTINGS, ['subscription_prefix' => 'SUB-', 'default_interval_count' => 1, 'default_interval_unit' => 'month', 'default_timing' => 'advance', 'renewal_notice_days' => 366])
            ->assertUnprocessable()->assertJsonValidationErrors(['renewal_notice_days' => 'Enter whole days, from 0 to 365.']);
        $this->putJson(self::SETTINGS, ['subscription_prefix' => 'SUB-', 'default_interval_count' => 1, 'default_interval_unit' => 'month', 'default_timing' => 'advance', 'renewal_confirmation' => true])
            ->assertOk()->assertJsonPath('data.renewal_confirmation', true)->assertJsonPath('data.renewal_notice_days', 30);
        Sanctum::actingAs($renewer);
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/renewal")->assertUnprocessable()
            ->assertJsonValidationErrors(['confirmed' => 'A renewal needs the customer\'s confirmation: tick it once they have confirmed it, and say how.']);
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/renewal", ['confirmed' => true])->assertUnprocessable()
            ->assertJsonValidationErrors(['confirmation' => 'Say how the customer confirmed it.']);
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/renewal", ['confirmed' => true, 'confirmation' => 'By phone on 20 Feb'])->assertOk()
            ->assertJsonPath('data.schedule.term.renewed.confirmation', 'By phone on 20 Feb')
            ->assertJsonPath('data.schedule.term.needs_confirmation', true)
            ->assertJsonPath('data.history.0.note', 'Term 2, 2 months from 01 Mar 2027. The customer confirmed it: By phone on 20 Feb.');
        Sanctum::actingAs($this->user);

        // On 1 Mar: March invoiced, and its second term begun as confirmed - its third not.
        $this->travelToDay('2027-03-01');
        $this->runSchedule('Billed 1 period.');
        $shown = $this->shown($sub);
        $this->assertSame([2, false, null], [$shown['schedule']['term']['number'], $shown['schedule']['term']['renews'], $shown['schedule']['term']['renewed']]);
        $this->assertSame("Term 2, 2 months from 01 Mar 2027, renewed as confirmed by {$name}.", $shown['history'][0]['note']);

        // Not renewed again: April invoiced, then on 1 May it expires - nothing invoiced from then.
        $this->travelToDay('2027-04-01');
        $this->runSchedule('Billed 1 period.');
        $this->travelToDay('2027-05-01');
        $this->runSchedule('Billed 0 periods.');
        $ended = $this->shown($sub);
        $this->assertSame(['expired', 'Its term ended on 30 Apr 2027: it was not renewed.', null], [$ended['status'], $ended['end_reason'], CustomerSubscription::find($sub['id'])->next_invoice_date]);
        $this->assertSame(['expired', 'active', '2027-05-01'], [$ended['history'][0]['event'], $ended['history'][0]['from_status'], $ended['history'][0]['effective_on']]);
        $this->assertSame(4, $this->periodsBilled($sub));
        $this->logged("Subscription {$sub['number']}'s term ended on 30 Apr 2027 and it expired: it was not renewed");

        // Ended: kept as it was.
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/renewal", ['confirmed' => true, 'confirmation' => 'Too late'])->assertStatus(409)
            ->assertJsonPath('message', "{$sub['number']} has ended: it is kept as it was.");
    }

    public function test_a_fixed_term_billed_in_arrears_expires_once_its_last_period_is_invoiced(): void
    {
        $sub = $this->subscribe($this->plan(2, 'fixed_term', ['timing' => 'arrears']));
        $this->runSchedule('Billed 0 periods.');

        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 1 period.');
        Mail::assertQueued(RecordMail::class, fn (RecordMail $mail) => $mail->mailSubject === "Your subscription {$sub['number']} ends on 28 Feb 2027"
            && str_contains($mail->body, 'ends on 28 Feb 2027, as its fixed term ends. To go on with it, reply to this e-mail.'));

        // On 1 Mar: February - its last period - invoiced, then it expires.
        $this->travelToDay('2027-03-01');
        $this->runSchedule('Billed 1 period.');
        $ended = $this->shown($sub);
        $this->assertSame(['expired', 'Its term ended on 28 Feb 2027: its fixed term was not renewed.'], [$ended['status'], $ended['end_reason']]);
        $this->assertSame(2, $this->periodsBilled($sub));
        $this->travelToDay('2027-04-01');
        $this->runSchedule('Billed 0 periods.');
    }

    public function test_its_renewal_is_changed_a_change_waiting_for_its_end_is_cancelled_and_a_scheduled_cancellation_stops_it(): void
    {
        $plan    = $this->plan(2);
        $sub     = $this->subscribe($plan);
        $ahead   = $this->subscribe($plan);
        $leaving = $this->subscribe($plan);
        $this->runSchedule('Billed 3 periods.');

        // Its next term's first period invoiced ahead: its renewal stays as it is.
        $this->postJson(self::SUBSCRIPTIONS."/{$ahead['id']}/invoice-now")->assertCreated();
        $this->postJson(self::SUBSCRIPTIONS."/{$ahead['id']}/invoice-now")->assertCreated();
        $this->putJson(self::SUBSCRIPTIONS."/{$ahead['id']}/renewal-method", ['renewal' => 'manual'])->assertStatus(409)
            ->assertJsonPath('message', 'Its next term is invoiced from 01 Mar 2027 already: it renews. Void that invoice first.');

        // Its cancellation scheduled: never renewed - kept first, to renew it otherwise.
        $this->postJson(self::SUBSCRIPTIONS."/{$leaving['id']}/cancellation", ['when' => 'period_end', 'reason' => 'Moving away', 'requested_by' => 'customer'])->assertOk();
        $this->putJson(self::SUBSCRIPTIONS."/{$leaving['id']}/renewal-method", ['renewal' => 'manual'])->assertStatus(409)
            ->assertJsonPath('message', "{$leaving['number']} is to be cancelled on 01 Feb 2027: it is not renewed. Keep it first.");

        // A change made for its next renewal on 1 Mar while it renews by itself - then its renewal changed: it ends with its term.
        $this->travelToDay('2027-02-01');
        $this->runSchedule('Billed 1 period.');
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/changes", ['lines' => [['plan_position' => 1, 'quantity' => '9']], 'effective' => 'renewal'])->assertOk();
        $this->putJson(self::SUBSCRIPTIONS."/{$sub['id']}/renewal-method", ['renewal' => 'fixed_term'])->assertOk()
            ->assertJsonPath('message', "Subscription {$sub['number']} now has Fixed-Term Expiry.")
            ->assertJsonPath('data.renewal', 'fixed_term')
            ->assertJsonPath('data.schedule.term.renews', false)
            ->assertJsonPath('data.history.0.event', 'renewal_changed')
            ->assertJsonPath('data.history.0.note', 'Automatic Renewal to Fixed-Term Expiry.');
        $this->putJson(self::SUBSCRIPTIONS."/{$sub['id']}/renewal-method", ['renewal' => 'fixed_term'])->assertUnprocessable()
            ->assertJsonValidationErrors(['renewal' => 'It is renewed so already.']);
        $this->logged("Changed the renewal of subscription {$sub['number']} from Automatic Renewal to Fixed-Term Expiry");

        // On 1 Mar it expires, nothing invoiced - its change cancelled. The one invoiced ahead renews.
        $this->travelToDay('2027-03-01');
        $this->runSchedule('Billed 0 periods.');
        $this->assertSame('expired', CustomerSubscription::find($sub['id'])->status);
        $this->assertSame(CustomerSubscriptionChange::CANCELLED, CustomerSubscriptionChange::query()->where('customer_subscription_id', $sub['id'])->sole()->status);
        $this->assertSame([2, 'active'], [CustomerSubscription::find($ahead['id'])->term_number, CustomerSubscription::find($ahead['id'])->status]);
        $this->assertSame('cancelled', CustomerSubscription::find($leaving['id'])->status);
    }
}
