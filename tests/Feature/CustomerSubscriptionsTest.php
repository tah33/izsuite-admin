<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\CustomerSubscription;
use App\Models\User\Item;
use App\Models\User\Location;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use App\Services\Api\Subscriptions\CustomerSubscriptionSchedule;
use App\Services\Shared\BusinessCalendar;
use App\Support\Permissions;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 20 Phase B1: customer subscriptions (sections 20.9 to 20.12) - made by
 * hand from an active plan's current version for a customer, at a location,
 * each per-unit line at its own quantity and the add-ons taken; a draft
 * changed, deleted or activated, activation checking what changed since and
 * keeping who, when, from where, how the customer agreed and the plan
 * version; the billing schedule from the anchor; the list and permissions.
 */
class CustomerSubscriptionsTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const SUBSCRIPTIONS = '/api/v1/subscriptions/subscriptions';

    private const PLANS = '/api/v1/subscriptions/plans';

    private User $user;

    private Workspace $business;

    private Location $dhaka;

    private Location $chattogram;

    private Contact $karim;

    private Item $support;

    private Item $seat;

    private Item $onboarding;

    /** Gold: 2 support hours at $50.00 and 5 seats at $10.00 each ($150.00 a month); its add-ons Onboarding once ($150.00) and Extra Support ($20.00 an hour). */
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
        $this->business->forceFill(['base_currency' => 'USD'])->save();
        $this->business->package()->associate(Package::where('key', 'premium')->sole())->save();

        $this->dhaka      = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK']);
        $this->chattogram = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Chattogram', 'code' => 'CTG']);
        $this->karim      = $this->business->contacts()->create(['name' => 'Karim Rahman', 'role' => 'customer', 'customer_payment_terms' => 7]);

        $this->support    = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Support Hours', 'unit' => 'Hour', 'sale_price' => '50.00']);
        $this->seat       = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Cloud Seat', 'unit' => 'Seat', 'sale_price' => '10.00']);
        $this->onboarding = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Onboarding', 'unit' => 'Session', 'sale_price' => '150.00']);

        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();

        $this->gold = $this->postJson(self::PLANS, [
            'code' => 'GOLD', 'name' => 'Gold', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active',
            'lines'  => [
                ['item_id' => $this->support->id, 'billing_model' => 'fixed', 'quantity' => '2', 'unit_price' => '50'],
                ['item_id' => $this->seat->id, 'billing_model' => 'per_unit', 'quantity' => '5', 'unit_price' => '10'],
            ],
            'addons' => [
                ['item_id' => $this->onboarding->id, 'billing_model' => 'one_time', 'quantity' => '1', 'unit_price' => '150', 'discountable' => false],
                ['item_id' => $this->support->id, 'description' => 'Extra Support', 'billing_model' => 'per_unit', 'quantity' => '1', 'unit_price' => '20'],
            ],
        ])->assertCreated()->json('data');
    }

    private function today(): CarbonImmutable
    {
        return app(BusinessCalendar::class)->today($this->business);
    }

    /** A member whose role holds $permissions, and what they need - at $locations (null: every one). */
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

    /** Karim on Gold at Dhaka from today: 8 seats, both add-ons (2 hours of Extra Support) - a draft, unless $fields say otherwise. */
    private function subscribe(array $fields = []): TestResponse
    {
        return $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => $this->karim->id, 'customer_plan_id' => $this->gold['id'], 'plan_version' => 1, 'location_id' => $this->dhaka->id,
            'start_date' => $this->today()->toDateString(),
            'lines'      => [['quantity' => null], ['quantity' => '8']],
            'addons'     => [['index' => 0], ['index' => 1, 'quantity' => '2']],
            'invoice_method' => 'issue', 'payment_terms' => 15, 'customer_reference' => ' PO-7 ', 'notes' => 'Billed to the head office.',
            ...$fields,
        ]);
    }

    /** $subscription's form as saved, to send back with $changes. */
    private function form(array $subscription, array $changes = []): array
    {
        return [
            'contact_id' => $subscription['contact']['id'], 'customer_plan_id' => $subscription['plan']['id'], 'plan_version' => $subscription['plan_version'],
            'location_id' => $subscription['location']['id'], 'start_date' => $subscription['start_date'], 'anchor_date' => $subscription['anchor_date'],
            'lines'  => array_map(fn (array $line) => ['quantity' => $line['quantity']], $subscription['lines']),
            'addons' => array_map(fn (array $line) => ['index' => $line['plan_position'], 'quantity' => $line['quantity']], $subscription['addons']),
            'invoice_method' => $subscription['invoice_method'], 'payment_terms' => $subscription['payment_terms'],
            ...$changes,
        ];
    }

    public function test_a_subscription_is_made_as_a_draft_from_an_active_plans_version(): void
    {
        $this->postJson(self::PLANS, [
            'code' => 'DRAFTY', 'name' => 'Drafty', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance',
            'lines' => [['item_id' => $this->support->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '5']],
        ])->assertCreated();

        // Only an active plan is offered; a new subscription's invoices as Settings → Customer Subscriptions says.
        $this->getJson(self::SUBSCRIPTIONS.'/options')->assertOk()
            ->assertJsonPath('data.plans.*.code', ['GOLD'])
            ->assertJsonPath('data.plans.0.version', 1)
            ->assertJsonPath('data.invoice_method', 'draft')
            ->assertJsonPath('data.today', $this->today()->toDateString());

        $today = $this->today();
        $sub   = $this->subscribe()->assertCreated()
            ->assertJsonPath('message', 'Subscription SUB-00001 added as a draft.')
            ->assertJsonPath('data.number', 'SUB-00001')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.contact.name', 'Karim Rahman')
            ->assertJsonPath('data.plan', ['id' => $this->gold['id'], 'code' => 'GOLD', 'name' => 'Gold', 'version' => 1])
            ->assertJsonPath('data.plan_version', 1)
            ->assertJsonPath('data.location.name', 'Dhaka')
            ->assertJsonPath('data.currency', 'USD')
            ->assertJsonPath('data.anchor_date', $today->toDateString())
            ->assertJsonPath('data.interval_unit', 'month')
            ->assertJsonPath('data.timing', 'advance')
            ->assertJsonPath('data.invoice_method', 'issue')
            ->assertJsonPath('data.payment_terms', 15)
            ->assertJsonPath('data.customer_reference', 'PO-7')
            // 2 hours at $50.00, 8 seats at $10.00, 2 hours of Extra Support at $20.00 - Onboarding once, aside.
            ->assertJsonPath('data.amount', '220.00')
            ->assertJsonPath('data.lines.*.quantity', ['2.000', '8.000'])
            ->assertJsonPath('data.lines.*.amount', ['100.00', '80.00'])
            ->assertJsonPath('data.addons.*.plan_position', [0, 1])
            ->assertJsonPath('data.addons.*.billing_model', ['one_time', 'per_unit'])
            ->assertJsonPath('data.addons.*.amount', ['150.00', '40.00'])
            ->assertJsonPath('data.addons.0.discountable', false)
            ->assertJsonPath('data.addons.1.description', 'Extra Support')
            ->assertJsonPath('data.schedule', [
                'period_start' => $today->toDateString(), 'period_end' => $today->addMonthNoOverflow()->subDay()->toDateString(), 'period_paused_days' => null, 'anchor_on' => $today->toDateString(),
                'first_invoice_date' => $today->toDateString(), 'next_invoice_date' => $today->toDateString(), 'unbilled_from' => null, 'unbilled_until' => null, 'partial' => null, 'next_renewal' => null, 'next_held' => false, 'resume_charge' => null,
                // Phase E4b: its plan has no term.
                'term' => null,
            ])
            ->assertJsonPath('data.activated_at', null)
            ->json('data');
        $this->assertTrue(ActivityLog::query()->where('description', 'Added subscription SUB-00001 for Karim Rahman on Gold (GOLD), as a draft')->exists());

        // The list: newest first, searched and filtered.
        $this->getJson(self::SUBSCRIPTIONS)->assertOk()->assertJsonPath('data', [[
            'id' => $sub['id'], 'number' => 'SUB-00001', 'customer' => 'Karim Rahman', 'plan' => 'Gold (GOLD)', 'status' => 'draft', 'dunning' => null, 'currency' => 'USD',
            'interval_count' => 1, 'interval_unit' => 'month', 'amount' => '220.00', 'has_usage' => false, 'next_invoice_date' => null, 'trial_end_date' => null, 'cancels_on' => null, 'timing' => 'advance',
            'pause' => null,
        ]])->assertJsonPath('pagination.total', 1);
        $this->getJson(self::SUBSCRIPTIONS.'?search=karim')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson(self::SUBSCRIPTIONS.'?search=00001')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson(self::SUBSCRIPTIONS.'?search=gold')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson(self::SUBSCRIPTIONS.'?search=zzz')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::SUBSCRIPTIONS.'?status=active')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::SUBSCRIPTIONS.'?plan_id='.$this->gold['id'])->assertOk()->assertJsonCount(1, 'data');

        // A draft is changed: its lines made again from the version, an add-on left out.
        $this->putJson(self::SUBSCRIPTIONS."/{$sub['id']}", $this->form($sub, ['lines' => [['quantity' => null], ['quantity' => '3']], 'addons' => [['index' => 1, 'quantity' => '1']]]))->assertOk()
            ->assertJsonPath('message', 'Subscription SUB-00001 saved.')
            ->assertJsonPath('data.amount', '150.00')
            ->assertJsonPath('data.addons.*.plan_position', [1]);

        // Numbered after the settings' prefix; deleted while a draft.
        $this->putJson('/api/v1/business-settings/subscriptions', ['subscription_prefix' => 'mem/', 'default_interval_count' => 1, 'default_interval_unit' => 'month', 'default_timing' => 'advance', 'default_invoice_method' => 'issue_email'])->assertOk()
            ->assertJsonPath('data.default_invoice_method', 'issue_email');
        $second = $this->subscribe()->assertCreated()->assertJsonPath('data.number', 'MEM/00002')->json('data');
        $this->getJson(self::SUBSCRIPTIONS.'/options')->assertOk()->assertJsonPath('data.invoice_method', 'issue_email');
        $this->deleteJson(self::SUBSCRIPTIONS."/{$second['id']}")->assertOk()->assertJsonPath('message', 'Subscription deleted.');
        $this->assertSame(1, CustomerSubscription::count());
        $this->assertTrue(ActivityLog::query()->where('description', 'Deleted subscription MEM/00002 for Karim Rahman on Gold (GOLD)')->exists());
    }

    public function test_with_subscriptions_off_its_records_are_only_read(): void
    {
        $id = $this->subscribe()->assertCreated()->json('data.id');

        $this->postJson('/api/v1/apps/subscriptions/deactivate')->assertOk();

        $this->getJson(self::SUBSCRIPTIONS)->assertOk()->assertJsonPath('data.0.id', $id);
        $this->getJson(self::SUBSCRIPTIONS."/{$id}")->assertOk()->assertJsonPath('data.status', 'draft');
        $this->getJson(self::PLANS."/{$this->gold['id']}")->assertOk()->assertJsonPath('data.code', 'GOLD');
        foreach (['recurring-invoices', 'usage'] as $list) {
            $this->getJson("/api/v1/subscriptions/{$list}")->assertOk();
        }
        $this->postJson(self::SUBSCRIPTIONS."/{$id}/activate")->assertForbidden();
        $this->deleteJson(self::SUBSCRIPTIONS."/{$id}")->assertForbidden();
    }

    public function test_what_a_subscription_is_refused(): void
    {
        $supplier = $this->business->contacts()->create(['name' => 'Bay Traders', 'role' => 'supplier']);
        $inactive = $this->business->contacts()->create(['name' => 'Old Customer', 'role' => 'customer', 'is_active' => false]);
        $drafty   = $this->postJson(self::PLANS, [
            'code' => 'DRAFTY', 'name' => 'Drafty', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance',
            'lines' => [['item_id' => $this->support->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '5']],
        ])->json('data');
        $today = $this->today();

        $this->subscribe(['contact_id' => $supplier->id])->assertUnprocessable()->assertJsonValidationErrors(['contact_id' => 'Bay Traders is a supplier. Choose a customer.']);
        $this->subscribe(['contact_id' => $inactive->id])->assertUnprocessable()->assertJsonValidationErrors(['contact_id' => 'Old Customer is inactive.']);
        $this->subscribe(['customer_plan_id' => $drafty['id']])->assertUnprocessable()->assertJsonValidationErrors(['customer_plan_id' => 'Drafty is not active: only an active plan takes new subscriptions.']);
        $this->subscribe(['plan_version' => 2])->assertUnprocessable()->assertJsonValidationErrors(['plan_version' => 'Gold is now version 1. Look at its lines again.']);

        // A start no more than 31 days back, within a year; an anchor on it or within one period after it.
        $this->subscribe(['start_date' => $today->subDays(32)->toDateString()])->assertUnprocessable()
            ->assertJsonValidationErrors(['start_date' => 'Start it no earlier than '.$today->subDays(31)->format('j M Y').'.']);
        $this->subscribe(['start_date' => $today->subDays(31)->toDateString()])->assertCreated();
        $this->subscribe(['start_date' => $today->addYear()->addDay()->toDateString()])->assertUnprocessable()->assertJsonValidationErrors(['start_date' => 'Start it within a year from today.']);
        $this->subscribe(['anchor_date' => $today->subDay()->toDateString()])->assertUnprocessable()->assertJsonValidationErrors(['anchor_date' => 'Anchor it on its start or after it.']);
        $this->subscribe(['anchor_date' => $today->addMonthNoOverflow()->toDateString()])->assertUnprocessable()
            ->assertJsonValidationErrors(['anchor_date' => 'Anchor it within one billing period of its start: before '.$today->addMonthNoOverflow()->format('j M Y').'.']);

        // A quantity for each of the plan's lines, needed where it is priced by quantity; the add-ons the plan has, each once.
        $this->subscribe(['lines' => [['quantity' => '8']]])->assertUnprocessable()->assertJsonValidationErrors(['lines' => 'Give each of the plan\'s lines its quantity.']);
        $this->subscribe(['lines' => [['quantity' => null], ['quantity' => null]]])->assertUnprocessable()->assertJsonValidationErrors(['lines.1.quantity' => 'Enter how many it takes.']);
        $this->subscribe(['lines' => [['quantity' => null], ['quantity' => '0']]])->assertUnprocessable()->assertJsonValidationErrors(['lines.1.quantity']);
        $this->subscribe(['addons' => [['index' => 2]]])->assertUnprocessable()->assertJsonValidationErrors(['addons.0.index' => 'Choose one of the plan\'s add-ons.']);
        $this->subscribe(['addons' => [['index' => 1, 'quantity' => '1'], ['index' => 1, 'quantity' => '2']]])->assertUnprocessable()->assertJsonValidationErrors(['addons.0.index' => 'An add-on is taken once.']);
        $this->subscribe(['invoice_method' => 'charge'])->assertUnprocessable()->assertJsonValidationErrors(['invoice_method']);

        // Another business's customer is none of this one's.
        $other = $this->businessOf(User::factory()->create());
        $this->subscribe(['contact_id' => $other->contacts()->create(['name' => 'Elsewhere', 'role' => 'customer'])->id])->assertUnprocessable()
            ->assertJsonValidationErrors(['contact_id' => 'Choose one of your customers.']);

        // A member makes subscriptions at their own locations only.
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.create'], [$this->dhaka->id]));
        $this->subscribe(['location_id' => $this->chattogram->id])->assertUnprocessable()->assertJsonValidationErrors(['location_id' => 'Choose one of your locations.']);
        $this->subscribe()->assertCreated();
    }

    public function test_activation_keeps_who_when_from_where_how_agreed_and_the_plan_version(): void
    {
        $sub = $this->subscribe()->json('data');

        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/activate", [])->assertUnprocessable()->assertJsonValidationErrors(['agreed' => 'Confirm the customer has agreed to it.']);
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/activate", ['agreed' => true, 'agreement' => ' Signed order form '])->assertOk()
            ->assertJsonPath('message', 'Subscription SUB-00001 activated.')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.activated_by', trim("{$this->user->first_name} {$this->user->last_name}"))
            ->assertJsonPath('data.activation_source', 'manual')
            ->assertJsonPath('data.agreement', 'Signed order form')
            ->assertJsonPath('data.plan_version', 1)
            ->assertJsonPath('data.schedule.next_invoice_date', $this->today()->toDateString());
        $this->assertNotNull(CustomerSubscription::find($sub['id'])->activated_at);
        $this->assertTrue(ActivityLog::query()->where('description', 'Activated subscription SUB-00001 for Karim Rahman on Gold (GOLD), on version 1')->exists());
        $this->getJson(self::SUBSCRIPTIONS.'?status=active')->assertOk()->assertJsonPath('data.0.next_invoice_date', $this->today()->toDateString());

        // Once active, it is kept as it was activated.
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/activate", ['agreed' => true])->assertStatus(409)->assertJsonPath('message', 'SUB-00001 is active already.');
        $this->putJson(self::SUBSCRIPTIONS."/{$sub['id']}", $this->form($sub))->assertStatus(409)->assertJsonPath('message', 'SUB-00001 is active: it keeps the terms it was activated on.');
        $this->deleteJson(self::SUBSCRIPTIONS."/{$sub['id']}")->assertStatus(409)->assertJsonPath('message', 'SUB-00001 has been activated, so it is kept.');

        // Activated at once, its agreement confirmed; anchored later, the days before it are prorated on its first invoice - a new plan's policy to start with (Phase D2a).
        $this->subscribe(['status' => 'active'])->assertUnprocessable()->assertJsonValidationErrors(['agreed']);
        $anchor = $this->today()->addDays(10);
        $this->subscribe(['status' => 'active', 'agreed' => true, 'anchor_date' => $anchor->toDateString()])->assertCreated()
            // The one refused took no number.
            ->assertJsonPath('message', 'Subscription SUB-00002 added and activated.')
            ->assertJsonPath('data.agreement', null)
            ->assertJsonPath('data.schedule.unbilled_until', null)
            ->assertJsonPath('data.schedule.partial.ends_on', $anchor->subDay()->toDateString())
            ->assertJsonPath('data.schedule.partial.bill_on', $anchor->toDateString())
            ->assertJsonPath('data.schedule.first_invoice_date', $anchor->toDateString())
            ->assertJsonPath('data.schedule.next_invoice_date', $anchor->toDateString());

        // In arrears, a period is invoiced once it is over.
        $arrears = $this->postJson(self::PLANS, [
            'code' => 'LATER', 'name' => 'Later', 'currency' => 'USD', 'interval_count' => 2, 'interval_unit' => 'week', 'timing' => 'arrears', 'status' => 'active',
            'lines' => [['item_id' => $this->support->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '30']],
        ])->json('data');
        $this->subscribe(['customer_plan_id' => $arrears['id'], 'lines' => [['quantity' => null]], 'addons' => [], 'status' => 'active', 'agreed' => true])->assertCreated()
            ->assertJsonPath('data.amount', '30.00')
            ->assertJsonPath('data.interval_count', 2)
            ->assertJsonPath('data.schedule.next_invoice_date', $this->today()->addWeeks(2)->toDateString());
    }

    public function test_activation_checks_what_has_changed_since_the_draft(): void
    {
        $sub = $this->subscribe()->json('data');

        // The plan moved on: the draft takes its new version before it is activated.
        $plan = $this->getJson(self::PLANS."/{$this->gold['id']}")->json('data');
        $this->putJson(self::PLANS."/{$this->gold['id']}", [
            ...collect($plan)->only(['code', 'name', 'description', 'currency', 'interval_count', 'interval_unit', 'timing', 'payment_terms', 'notes'])->all(),
            'lines'  => [['id' => $plan['lines'][0]['id'], 'item_id' => $this->support->id, 'billing_model' => 'fixed', 'quantity' => '2', 'unit_price' => '55'], ['id' => $plan['lines'][1]['id'], 'item_id' => $this->seat->id, 'billing_model' => 'per_unit', 'quantity' => '5', 'unit_price' => '10']],
            'addons' => [],
        ])->assertOk()->assertJsonPath('data.version', 2);
        $this->getJson(self::SUBSCRIPTIONS."/{$sub['id']}")->assertOk()->assertJsonPath('data.plan_version', 1);
        $this->getJson(self::SUBSCRIPTIONS.'/options')->assertOk()->assertJsonPath('data.plans.0.version', 2);
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/activate", ['agreed' => true])->assertStatus(409)
            ->assertJsonPath('message', 'Gold is now version 2. Use it in this subscription, and save it, before activating.');
        $this->putJson(self::SUBSCRIPTIONS."/{$sub['id']}", $this->form($sub, ['addons' => []]))->assertUnprocessable()->assertJsonValidationErrors(['plan_version' => 'Gold is now version 2. Look at its lines again.']);
        $this->putJson(self::SUBSCRIPTIONS."/{$sub['id']}", $this->form($sub, ['plan_version' => 2, 'addons' => []]))->assertOk()
            ->assertJsonPath('data.plan_version', 2)
            ->assertJsonPath('data.amount', '190.00');

        // Its customer, plan, items and start, as they are now.
        $this->karim->update(['is_active' => false]);
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/activate", ['agreed' => true])->assertStatus(409)
            ->assertJsonPath('message', 'Karim Rahman is inactive. Make them active, or choose another customer, first.');
        $this->karim->update(['is_active' => true]);

        $this->postJson(self::PLANS."/{$this->gold['id']}/status", ['status' => 'inactive'])->assertOk();
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/activate", ['agreed' => true])->assertStatus(409)
            ->assertJsonPath('message', 'Gold is not active: only an active plan takes new subscriptions.');
        $this->postJson(self::PLANS."/{$this->gold['id']}/status", ['status' => 'active'])->assertOk();

        $this->seat->update(['is_active' => false]);
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/activate", ['agreed' => true])->assertStatus(409)->assertJsonPath('message', 'Cloud Seat is inactive. Make it active first.');
        $this->seat->update(['is_active' => true]);

        $this->travel(32)->days();
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/activate", ['agreed' => true])->assertStatus(409)->assertJsonPath('message', 'It starts more than 31 days ago. Change its start first.');
        $this->travelBack();

        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/activate", ['agreed' => true])->assertOk()->assertJsonPath('data.plan_version', 2);
    }

    public function test_the_schedule_counts_its_periods_from_the_anchor(): void
    {
        $schedule = app(CustomerSubscriptionSchedule::class);
        $starts   = fn (string $anchor, int $count, string $unit, int $periods) => array_map(fn (int $n) => $schedule->periodStart($anchor, $count, $unit, $n)->toDateString(), range(0, $periods - 1));

        // An anchor on the 31st: the last day of a shorter month, then its own day again.
        $this->assertSame(['2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30', '2027-05-31'], $starts('2027-01-31', 1, 'month', 5));
        $this->assertSame(['2027-01-30', '2027-04-30', '2027-07-30'], $starts('2027-01-30', 3, 'month', 3));
        $this->assertSame(['2028-02-29', '2029-02-28', '2032-02-29'], [$starts('2028-02-29', 1, 'year', 2)[0], $starts('2028-02-29', 1, 'year', 2)[1], $schedule->periodStart('2028-02-29', 1, 'year', 4)->toDateString()]);
        $this->assertSame(['2027-03-05', '2027-03-19', '2027-04-02'], $starts('2027-03-05', 2, 'week', 3));
        $this->assertSame(['2027-03-05', '2027-03-15'], $starts('2027-03-05', 10, 'day', 2));

        // The period a day falls in - the first, before the anchor.
        $period = fn (string $day) => array_map(fn ($part) => is_int($part) ? $part : $part->toDateString(), $schedule->periodOn('2027-01-31', 1, 'month', $day));
        $this->assertSame([0, '2027-01-31', '2027-02-27'], $period('2027-01-10'));
        $this->assertSame([1, '2027-02-28', '2027-03-30'], $period('2027-03-15'));
        $this->assertSame([2, '2027-03-31', '2027-04-29'], $period('2027-03-31'));
        $this->assertSame([25, '2029-02-28', '2029-03-30'], $period('2029-03-30'));

        // Invoiced on a period's first day, or - in arrears - the day after its last.
        $this->assertSame('2027-02-28', $schedule->invoiceDate('2027-01-31', 1, 'month', 'advance', 1)->toDateString());
        $this->assertSame('2027-03-31', $schedule->invoiceDate('2027-01-31', 1, 'month', 'arrears', 1)->toDateString());
    }

    public function test_permissions_and_locations(): void
    {
        $dhaka = $this->subscribe()->json('data');
        $ctg   = $this->subscribe(['location_id' => $this->chattogram->id])->json('data');

        // View Subscriptions: read only.
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.view']));
        $this->getJson(self::SUBSCRIPTIONS)->assertOk()->assertJsonCount(2, 'data');
        $this->getJson(self::SUBSCRIPTIONS."/{$dhaka['id']}")->assertOk();
        $this->getJson(self::SUBSCRIPTIONS.'/options')->assertForbidden();
        $this->subscribe()->assertForbidden();
        $this->postJson(self::SUBSCRIPTIONS."/{$dhaka['id']}/activate", ['agreed' => true])->assertForbidden();
        $this->deleteJson(self::SUBSCRIPTIONS."/{$dhaka['id']}")->assertForbidden();

        // Create Subscriptions: drafts, never activated by them.
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.create']));
        $draft = $this->subscribe()->assertCreated()->json('data');
        $this->subscribe(['status' => 'active', 'agreed' => true])->assertForbidden();
        $this->postJson(self::SUBSCRIPTIONS."/{$draft['id']}/activate", ['agreed' => true])->assertForbidden();
        $this->deleteJson(self::SUBSCRIPTIONS."/{$draft['id']}")->assertOk();

        // Activate Subscriptions: another's draft activated.
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.activate']));
        $this->subscribe()->assertForbidden();
        $this->postJson(self::SUBSCRIPTIONS."/{$dhaka['id']}/activate", ['agreed' => true])->assertOk();

        // At one location, only its subscriptions.
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.create'], [$this->chattogram->id]));
        $this->getJson(self::SUBSCRIPTIONS)->assertOk()->assertJsonPath('data.*.id', [$ctg['id']]);
        $this->getJson(self::SUBSCRIPTIONS."/{$dhaka['id']}")->assertNotFound();
        $this->putJson(self::SUBSCRIPTIONS."/{$dhaka['id']}", $this->form($dhaka))->assertNotFound();

        // Turned off, they can be read but not changed.
        Sanctum::actingAs($this->user);
        $this->postJson('/api/v1/apps/subscriptions/deactivate')->assertOk();
        $this->getJson(self::SUBSCRIPTIONS)->assertOk();
        $this->subscribe()->assertForbidden();
    }

    public function test_what_a_subscription_keeps_is_not_deleted_and_moves_with_a_merged_customer(): void
    {
        $sub = $this->subscribe(['addons' => []])->json('data');

        // An item it bills, gone from the plan since, and a usage metric it meters by.
        $calls   = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'API Usage', 'unit' => 'Call', 'sale_price' => '1.00']);
        $metric  = $this->postJson('/api/v1/subscriptions/usage-metrics', ['code' => 'API-CALLS', 'name' => 'API Calls', 'unit' => 'call'])->assertCreated()->json('data');
        $metered = $this->postJson(self::PLANS, [
            'code' => 'METER', 'name' => 'Metered', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active',
            'lines' => [['item_id' => $calls->id, 'billing_model' => 'metered', 'usage_metric_id' => $metric['id'], 'included_quantity' => '100', 'unit_price' => '1']],
        ])->json('data');
        $this->subscribe(['customer_plan_id' => $metered['id'], 'lines' => [['quantity' => null]], 'addons' => []])->assertCreated()
            ->assertJsonPath('data.amount', '0.00')
            ->assertJsonPath('data.lines.0.usage_metric', 'API Calls')
            ->assertJsonPath('data.lines.0.included_quantity', '100.000');
        $this->getJson(self::SUBSCRIPTIONS.'?plan_id='.$metered['id'])->assertOk()->assertJsonPath('data.0.has_usage', true);
        $this->putJson(self::PLANS."/{$metered['id']}", [
            'code' => 'METER', 'name' => 'Metered', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance',
            'lines' => [['item_id' => $this->support->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '9']],
        ])->assertOk();

        $this->deleteJson("/api/v1/items/{$calls->id}")->assertStatus(409)->assertJsonPath('message', 'This item is on customer subscriptions, so it cannot be deleted. Deactivate it instead.');
        $this->getJson('/api/v1/subscriptions/usage-metrics')->assertOk()->assertJsonPath('data.0.in_use', true);
        $this->deleteJson("/api/v1/subscriptions/usage-metrics/{$metric['id']}")->assertStatus(409)->assertJsonPath('message', 'A subscription meters API Calls, so it is kept. Make it inactive instead.');

        // A customer with subscriptions is kept; merged into another, they go with it.
        $this->deleteJson("/api/v1/contacts/{$this->karim->id}")->assertStatus(409)->assertJsonPath('message', 'This contact has subscriptions, so it cannot be deleted. Deactivate it instead.');
        $kept = $this->business->contacts()->create(['name' => 'Karim R.', 'role' => 'customer']);
        $this->getJson("/api/v1/contacts/{$kept->id}/merge?merged_id={$this->karim->id}")->assertOk()->assertJsonPath('data.moving.subscriptions', 2);
        $this->postJson("/api/v1/contacts/{$kept->id}/merge", ['merged_id' => $this->karim->id])->assertOk();
        $this->getJson(self::SUBSCRIPTIONS."/{$sub['id']}")->assertOk()->assertJsonPath('data.contact.name', 'Karim R.');
    }
}
