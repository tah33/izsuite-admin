<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\CustomerUsageMetric;
use App\Models\User\CustomerUsageRecord;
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
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 20 Phase F1: usage records (section 20.23) - a subscription's usage of
 * the metrics it meters, recorded under Record Usage:
 *
 * - of a metric one of its metered lines or usage-based add-ons meters, for
 *   a day it was billed for - not as a draft, in its trial, on a day to
 *   come, before it was billed, after it ended, nor on a day paused unless
 *   its billing continued - its reference its own;
 * - approved at once by someone who may approve usage, else waiting for it;
 *   rejected, or reversed once approved, with why - never changed;
 * - its Usage card summing each billing period's usage of each metered line
 *   against what it includes, at its price; the Usage page;
 * - a metric with usage recorded kept.
 */
class CustomerUsageRecordsTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const SUBSCRIPTIONS = '/api/v1/subscriptions/subscriptions';

    private const USAGE = '/api/v1/subscriptions/usage';

    private User $user;

    private Workspace $business;

    private Location $dhaka;

    private Location $chattogram;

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

        $this->dhaka      = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK']);
        $this->chattogram = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Chattogram', 'code' => 'CTG']);
        $this->karim      = $this->business->contacts()->create(['name' => 'Karim Rahman', 'role' => 'customer', 'email' => 'karim@example.test', 'customer_payment_terms' => 7]);
        $this->support    = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Support Hours', 'unit' => 'Hour', 'sale_price' => '50']);

        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();

        foreach ([['CALLS', 'API Calls', 'call'], ['STORAGE', 'Storage', 'GB'], ['SMS', 'Text Messages', 'message']] as [$code, $name, $unit]) {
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
                ['item_id' => $this->support->id, 'description' => 'API calls', 'billing_model' => 'metered', 'usage_metric_id' => $this->metrics['CALLS']->id, 'included_quantity' => '1000', 'unit_price' => '0.02'],
            ],
            'addons' => [
                ['item_id' => $this->support->id, 'description' => 'Storage', 'billing_model' => 'metered', 'usage_metric_id' => $this->metrics['STORAGE']->id, 'included_quantity' => '10', 'unit_price' => '0.50'],
            ],
            ...$fields,
        ])->assertCreated()->json('data');
    }

    /** Karim on $plan at Dhaka from today, anchored on it, with its storage add-on, activated at once and issued automatically - as $fields say otherwise. */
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

    private function member(array $permissions, ?array $locations = null): User
    {
        $user   = User::factory()->create(['first_name' => 'Rina', 'last_name' => 'Akter']);
        $role   = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => Permissions::expand($permissions)]);
        $member = $this->business->members()->create([
            'user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id,
            'location_access' => $locations === null ? WorkspaceMember::ALL_LOCATIONS : WorkspaceMember::SELECTED_LOCATIONS,
        ]);
        $member->locations()->sync($locations ?? []);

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

    public function test_usage_is_recorded_of_a_metric_it_meters_its_reference_its_own(): void
    {
        $sub = $this->subscribe($this->plan());
        $this->travelToDay('2027-01-14');

        // Approved at once - its owner may approve usage - numbered from 1.
        $first = $this->record($sub, 'CALLS', '12500', '2027-01-14', ['reference' => ' LOG-0114 ', 'note' => 'Gateway log'])->assertCreated()
            ->assertJsonPath('message', 'Usage 1 of SUB-00001 recorded.')->json('data');
        $this->assertSame(
            [1, ['id' => $sub['id'], 'number' => 'SUB-00001', 'customer' => 'Karim Rahman'], ['code' => 'CALLS', 'name' => 'API Calls', 'unit' => 'call'], '2027-01-14', '12500.000', 'LOG-0114', 'Gateway log', 'approved', null, $this->user->name, null, null],
            [$first['number'], $first['subscription'], $first['metric'], $first['used_on'], $first['quantity'], $first['reference'], $first['note'], $first['status'], $first['reason'], $first['recorded_by'], $first['decided_by'], $first['decided_at']],
        );
        $this->logged('Recorded usage 1 of subscription SUB-00001: API Calls (CALLS), 12,500 on 14 Jan 2027');

        // Of a metric it meters - on a line or an add-on it took.
        $this->record($sub, 'SMS', '5', '2027-01-14')->assertUnprocessable()->assertJsonValidationErrors(['usage_metric_id' => 'SUB-00001 does not meter that: choose one of the metrics it meters.']);
        $this->record($sub, 'STORAGE', '2.5', '2027-01-14')->assertCreated()->assertJsonPath('data.number', 2)->assertJsonPath('data.quantity', '2.500');
        $this->logged('Recorded usage 2 of subscription SUB-00001: Storage (STORAGE), 2.5 on 14 Jan 2027');

        // How much: more than 0, to 3 places.
        $this->record($sub, 'CALLS', '0', '2027-01-14')->assertUnprocessable()->assertJsonValidationErrors(['quantity' => 'Enter more than 0.']);
        $this->record($sub, 'CALLS', '1.2345', '2027-01-14')->assertUnprocessable()->assertJsonValidationErrors(['quantity' => 'Enter how much was used to no more than 3 decimal places.']);
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/usage", [])->assertUnprocessable()
            ->assertJsonValidationErrors(['usage_metric_id' => 'Choose what was used.', 'used_on' => 'Enter the day it was used.', 'quantity' => 'Enter how much was used.']);

        // Its reference its own among its usage of that metric that counts - another metric's free to share it.
        $this->record($sub, 'CALLS', '10', '2027-01-13', ['reference' => 'LOG-0114'])->assertUnprocessable()
            ->assertJsonValidationErrors(['reference' => "Usage 1 of SUB-00001's API Calls has this reference already."]);
        $this->record($sub, 'STORAGE', '1', '2027-01-13', ['reference' => 'LOG-0114'])->assertCreated()->assertJsonPath('data.number', 3);

        // Reversed, it no longer counts: its reference free again.
        $this->postJson(self::USAGE."/{$first['id']}/reverse", ['reason' => 'Counted twice by the gateway'])->assertOk();
        $this->record($sub, 'CALLS', '12000', '2027-01-14', ['reference' => 'LOG-0114'])->assertCreated()->assertJsonPath('data.number', 4);

        // Another business's subscription is not found.
        $this->postJson(self::SUBSCRIPTIONS.'/999/usage', ['usage_metric_id' => $this->metrics['CALLS']->id, 'used_on' => '2027-01-14', 'quantity' => '1'])->assertNotFound();
        $this->assertSame(4, CustomerUsageRecord::query()->count());
    }

    public function test_usage_is_recorded_only_for_a_day_it_was_billed_for(): void
    {
        $plan = $this->plan();
        $sub  = $this->subscribe($plan);
        $this->travelToDay('2027-01-10');

        $this->record($sub, 'CALLS', '1', '2027-01-11')->assertUnprocessable()->assertJsonValidationErrors(['used_on' => 'A day to come: usage is recorded once it is used.']);
        $this->record($sub, 'CALLS', '1', '2026-12-31')->assertUnprocessable()->assertJsonValidationErrors(['used_on' => 'SUB-00001 is billed from 01 Jan 2027: usage before then is not recorded.']);
        $this->record($sub, 'CALLS', '1', '2027-01-01')->assertCreated();

        // A draft, and one in its trial: none yet.
        $draft = $this->subscribe($plan, ['status' => 'draft']);
        $this->record($draft, 'CALLS', '1', '2027-01-10')->assertStatus(409)->assertJsonPath('message', "{$draft['number']} is a draft: its usage is recorded once it is active.");
        $trial = $this->subscribe($this->plan(['code' => 'TRY', 'name' => 'Try', 'trial_days' => 14]), ['trial_end_date' => '2027-01-24', 'anchor_date' => null]);
        $this->assertSame('trialing', $trial['status']);
        $this->record($trial, 'CALLS', '1', '2027-01-10')->assertStatus(409)->assertJsonPath('message', "{$trial['number']} is in its trial: its usage is recorded once it is active.");
        $later = $this->subscribe($plan, ['start_date' => '2027-01-20', 'anchor_date' => '2027-01-20']);
        $this->record($later, 'CALLS', '1', '2027-01-10')->assertStatus(409)->assertJsonPath('message', "{$later['number']} is billed from 20 Jan 2027: its usage is recorded from then.");
        $this->getJson(self::SUBSCRIPTIONS."/{$later['id']}/usage")->assertOk()->assertJsonPath('pagination.total', 0);

        // Paused, its billing stopped: none for its days paused - before them, and once resumed, as any other day.
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/pause", ['reason' => 'Customer travelling', 'billing' => 'stop', 'access' => 'keep', 'resumes_on' => null])->assertOk();
        $this->travelToDay('2027-01-12');
        $this->record($sub, 'CALLS', '1', '2027-01-11')->assertUnprocessable()
            ->assertJsonValidationErrors(['used_on' => 'SUB-00001 was paused then - from 10 Jan 2027, its billing not continued: no usage is recorded for its days paused.']);
        $this->record($sub, 'CALLS', '1', '2027-01-09')->assertCreated();
        $this->deleteJson(self::SUBSCRIPTIONS."/{$sub['id']}/pause")->assertOk();
        $this->record($sub, 'CALLS', '1', '2027-01-12')->assertCreated();
        $this->record($sub, 'CALLS', '1', '2027-01-10')->assertUnprocessable()->assertJsonValidationErrors(['used_on']);

        // Paused, its billing continued: billed as any other day.
        $other = $this->subscribe($plan);
        $this->postJson(self::SUBSCRIPTIONS."/{$other['id']}/pause", ['reason' => 'Customer travelling', 'billing' => 'continue', 'access' => 'keep', 'resumes_on' => null])->assertOk();
        $this->record($other, 'CALLS', '1', '2027-01-12')->assertCreated();

        // Cancelled at once: none from its day.
        $this->travelToDay('2027-01-20');
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/cancellation", ['when' => 'now', 'reason' => 'Chose another provider', 'requested_by' => 'customer', 'credit' => false])->assertOk();
        $this->record($sub, 'CALLS', '1', '2027-01-20')->assertUnprocessable()->assertJsonValidationErrors(['used_on' => 'SUB-00001 was billed until 19 Jan 2027: usage after then is not recorded.']);
        $this->record($sub, 'CALLS', '1', '2027-01-19')->assertCreated();
    }

    public function test_usage_waits_for_approval_unless_recorded_by_someone_who_may_approve_it_and_is_rejected_or_reversed_with_why(): void
    {
        $sub = $this->subscribe($this->plan());
        $this->travelToDay('2027-01-14');

        // Recorded by someone who may not approve usage: waiting.
        $recorder = $this->member(['subscriptions.usage.record']);
        Sanctum::actingAs($recorder);
        $waiting = $this->record($sub, 'CALLS', '800', '2027-01-14')->assertCreated()
            ->assertJsonPath('message', 'Usage 1 of SUB-00001 recorded, waiting for approval: it counts once someone who may approve usage approves it.')
            ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.recorded_by', 'Rina Akter')->json('data');
        $this->logged('Recorded usage 1 of subscription SUB-00001: API Calls (CALLS), 800 on 14 Jan 2027, waiting for approval');
        $this->postJson(self::USAGE."/{$waiting['id']}/approve")->assertForbidden();
        $this->postJson(self::USAGE."/{$waiting['id']}/reject", ['reason' => 'Mine'])->assertForbidden();

        // Neither recorded nor decided by someone who may only see it; seen at their locations only.
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.view']));
        $this->record($sub, 'CALLS', '1', '2027-01-14')->assertForbidden();
        $this->getJson(self::USAGE)->assertOk()->assertJsonPath('pagination.total', 1);
        Sanctum::actingAs($this->member(['subscriptions.usage.approve'], [$this->chattogram->id]));
        $this->getJson(self::USAGE)->assertOk()->assertJsonPath('pagination.total', 0);
        $this->postJson(self::USAGE."/{$waiting['id']}/approve")->assertNotFound();
        $this->getJson(self::SUBSCRIPTIONS."/{$sub['id']}/usage")->assertNotFound();

        // Approved: it counts - once.
        Sanctum::actingAs($this->user);
        $this->postJson(self::USAGE."/{$waiting['id']}/approve")->assertOk()->assertJsonPath('message', 'Usage 1 of SUB-00001 approved: it counts.')
            ->assertJsonPath('data.status', 'approved')->assertJsonPath('data.decided_by', $this->user->name);
        $this->logged('Approved usage 1 of subscription SUB-00001: API Calls (CALLS), 800 on 14 Jan 2027');
        $this->postJson(self::USAGE."/{$waiting['id']}/approve")->assertStatus(409)->assertJsonPath('message', 'Usage 1 of SUB-00001 is approved already.');
        $this->postJson(self::USAGE."/{$waiting['id']}/reject", ['reason' => 'Wrong'])->assertStatus(409)->assertJsonPath('message', 'Usage 1 of SUB-00001 is approved: reverse it instead.');

        // Reversed, with why: it no longer counts - never changed again.
        $this->postJson(self::USAGE."/{$waiting['id']}/reverse", [])->assertUnprocessable()->assertJsonValidationErrors(['reason' => 'Say why it does not count.']);
        $this->postJson(self::USAGE."/{$waiting['id']}/reverse", ['reason' => 'Counted twice by the gateway'])->assertOk()
            ->assertJsonPath('message', 'Usage 1 of SUB-00001 reversed: it no longer counts.')
            ->assertJsonPath('data.status', 'reversed')->assertJsonPath('data.reason', 'Counted twice by the gateway')->assertJsonPath('data.decided_by', $this->user->name);
        $this->logged('Reversed usage 1 of subscription SUB-00001 (API Calls (CALLS), 800 on 14 Jan 2027): Counted twice by the gateway');
        $this->postJson(self::USAGE."/{$waiting['id']}/reverse", ['reason' => 'Again'])->assertStatus(409)->assertJsonPath('message', 'Usage 1 of SUB-00001 is reversed already.');
        $this->postJson(self::USAGE."/{$waiting['id']}/approve")->assertStatus(409)->assertJsonPath('message', 'Usage 1 of SUB-00001 is reversed already.');

        // Waiting, it is rejected - not reversed.
        Sanctum::actingAs($recorder);
        $second = $this->record($sub, 'STORAGE', '4', '2027-01-13')->assertCreated()->json('data');
        Sanctum::actingAs($this->user);
        $this->postJson(self::USAGE."/{$second['id']}/reverse", ['reason' => 'Wrong'])->assertStatus(409)->assertJsonPath('message', 'Usage 2 of SUB-00001 waits for approval: reject it instead.');
        $this->postJson(self::USAGE."/{$second['id']}/reject", ['reason' => 'Not this customer\'s storage'])->assertOk()
            ->assertJsonPath('message', 'Usage 2 of SUB-00001 rejected: it does not count.')->assertJsonPath('data.status', 'rejected');
        $this->logged('Rejected usage 2 of subscription SUB-00001 (Storage (STORAGE), 4 on 13 Jan 2027): Not this customer\'s storage');
        $this->assertSame(['reversed', 'rejected'], CustomerUsageRecord::query()->orderBy('id')->pluck('status')->all());
    }

    public function test_its_usage_card_sums_each_billing_periods_usage_of_each_metered_line(): void
    {
        $sub = $this->subscribe($this->plan());
        $this->travelToDay('2027-01-20');

        $this->getJson(self::SUBSCRIPTIONS."/{$sub['id']}/usage")->assertOk()->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.lines.0.used', '0.000')->assertJsonPath('data.0.lines.0.amount', '0.00');

        $this->record($sub, 'CALLS', '600', '2027-01-05')->assertCreated();
        $this->record($sub, 'CALLS', '700.5', '2027-01-20')->assertCreated();
        $this->record($sub, 'STORAGE', '12.5', '2027-01-31')->assertUnprocessable();
        $this->record($sub, 'STORAGE', '12.5', '2027-01-19')->assertCreated();
        $reversed = $this->record($sub, 'CALLS', '5000', '2027-01-19')->assertCreated()->json('data');
        $this->postJson(self::USAGE."/{$reversed['id']}/reverse", ['reason' => 'Test traffic'])->assertOk();
        Sanctum::actingAs($this->member(['subscriptions.usage.record']));
        $this->record($sub, 'CALLS', '200', '2027-01-18')->assertCreated();
        Sanctum::actingAs($this->user);

        $this->travelToDay('2027-02-10');
        $this->record($sub, 'CALLS', '500', '2027-02-01')->assertCreated();

        $periods = $this->getJson(self::SUBSCRIPTIONS."/{$sub['id']}/usage")->assertOk()->assertJsonPath('pagination.total', 2)->json('data');
        $this->assertSame([[2, '2027-02-01', '2027-02-28', true], [1, '2027-01-01', '2027-01-31', false]], array_map(fn (array $period) => [$period['number'], $period['starts_on'], $period['ends_on'], $period['current']], $periods));

        // January: 1,300.5 calls approved, 200 waiting - 300.5 over 1,000 included at $0.02, $6.01; 12.5 GB, 2.5 over 10 at $0.50, $1.25.
        $shown = fn (array $period) => array_map(fn (array $line) => [$line['is_addon'], $line['metric']['name'], $line['used'], $line['waiting'], $line['included'], $line['over'], $line['unit_price'], $line['amount']], $period['lines']);
        $this->assertSame([
            [false, 'API Calls', '1300.500', '200.000', '1000.000', '300.500', '0.02', '6.01'],
            [true, 'Storage', '12.500', '0.000', '10.000', '2.500', '0.50', '1.25'],
        ], $shown($periods[1]));
        $this->assertSame([
            [false, 'API Calls', '500.000', '0.000', '1000.000', '0.000', '0.02', '0.00'],
            [true, 'Storage', '0.000', '0.000', '10.000', '0.000', '0.50', '0.00'],
        ], $shown($periods[0]));

        // Six periods a page, the latest first.
        $this->travelToDay('2027-09-02');
        $this->getJson(self::SUBSCRIPTIONS."/{$sub['id']}/usage")->assertOk()->assertJsonPath('pagination.total', 9)->assertJsonPath('data.0.number', 9)->assertJsonCount(6, 'data');
        $this->getJson(self::SUBSCRIPTIONS."/{$sub['id']}/usage?page=2")->assertOk()->assertJsonPath('data.0.number', 3)->assertJsonPath('data.2.number', 1)
            ->assertJsonPath('data.2.lines.0.used', '1300.500')->assertJsonCount(3, 'data');
    }

    public function test_the_usage_page_lists_searches_and_filters_usage_and_a_metric_with_usage_is_kept(): void
    {
        $plan = $this->plan();
        $sub  = $this->subscribe($plan);
        $rahim = $this->business->contacts()->create(['name' => 'Rahim Uddin', 'role' => 'customer', 'email' => 'rahim@example.test', 'customer_payment_terms' => 7]);
        $other = $this->subscribe($plan, ['contact_id' => $rahim->id]);
        $this->travelToDay('2027-01-14');

        $this->record($sub, 'CALLS', '100', '2027-01-12', ['reference' => 'LOG-0112'])->assertCreated();
        $this->record($sub, 'STORAGE', '3', '2027-01-13')->assertCreated();
        $this->record($other, 'CALLS', '50', '2027-01-14')->assertCreated();
        Sanctum::actingAs($this->member(['subscriptions.usage.record']));
        $this->record($other, 'STORAGE', '1', '2027-01-11')->assertCreated();
        Sanctum::actingAs($this->user);

        $listed = fn (string $query = '') => array_map(fn (array $record) => "{$record['subscription']['number']}/{$record['number']}", $this->getJson(self::USAGE.$query)->assertOk()->json('data'));
        $this->assertSame(['SUB-00002/1', 'SUB-00001/2', 'SUB-00001/1', 'SUB-00002/2'], $listed());
        $this->assertSame(['SUB-00002/1', 'SUB-00002/2'], $listed('?search=Rahim'));
        $this->assertSame(['SUB-00001/1'], $listed('?search=LOG-0112'));
        $this->assertSame(['SUB-00001/2', 'SUB-00002/2'], $listed('?search=storage'));
        $this->assertSame(['SUB-00001/2', 'SUB-00001/1'], $listed('?search=SUB-00001'));
        $this->assertSame(['SUB-00002/2'], $listed('?status=pending'));
        $this->assertSame(['SUB-00002/1', 'SUB-00001/1'], $listed("?usage_metric_id={$this->metrics['CALLS']->id}"));
        $this->assertSame(['SUB-00001/2', 'SUB-00001/1'], $listed("?subscription_id={$sub['id']}"));
        $this->getJson(self::USAGE.'?status=invoiced')->assertUnprocessable()->assertJsonValidationErrors(['status']);

        // A metric whose usage is recorded is kept - though nothing meters it any more.
        $storage = $this->metrics['STORAGE'];
        $storage->subscriptionLines()->delete();
        $storage->planLines()->delete();
        $this->deleteJson("/api/v1/subscriptions/usage-metrics/{$storage->id}")->assertStatus(409)->assertJsonPath('message', 'Usage of Storage is recorded, so it is kept. Make it inactive instead.');
        $this->deleteJson("/api/v1/subscriptions/usage-metrics/{$this->metrics['SMS']->id}")->assertOk();
    }
}
