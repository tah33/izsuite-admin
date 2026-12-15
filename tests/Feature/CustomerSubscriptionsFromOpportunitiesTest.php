<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\CrmOpportunity;
use App\Models\User\CustomerSubscription;
use App\Models\User\Item;
use App\Models\User\Location;
use App\Models\User\SalesTeam;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use App\Support\Permissions;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\MakesSalesDocuments;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 20 Phase I3: CRM's won opportunities becoming subscriptions - Create
 * Subscription offered on a won one, under Create Subscriptions while
 * Subscriptions is on; the form's options carrying its contact, location,
 * owner, team and interested items; the subscription keeping it - the
 * opportunity staying won, its value its own - or the one its quotation was
 * made from; each page linking the other, as the user sees it.
 * Wednesday 28 October 2026.
 */
class CustomerSubscriptionsFromOpportunitiesTest extends TestCase
{
    use MakesSalesDocuments;
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const SUBSCRIPTIONS = '/api/v1/subscriptions/subscriptions';

    private const OPPORTUNITIES = '/api/v1/crm/opportunities';

    private User $user;

    private Workspace $business;

    private Location $dhaka;

    private Location $chittagong;

    private Item $seat;

    private Item $onboarding;

    private SalesTeam $north;

    /** Gold: Support Hours, 2 fixed at 50.00, and Cloud Seats, 5 at 10.00 each; add-on Onboarding (once). */
    private int $gold;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Mail::fake();
        Http::fake(['*/forms/chromium/convert/html' => Http::response('%PDF-1.7 fake', 200)]);

        $this->offerSalesLite();
        $category = Application::sole()->category_id;

        foreach (['sales' => ['Sales', 10], 'crm' => ['CRM', 20], 'subscriptions' => ['Subscriptions', 50]] as $key => [$name, $sort]) {
            Application::create(['app_key' => $key, 'name' => $name, 'family_key' => $key, 'edition' => 'full', 'category_id' => $category, 'sort_order' => $sort, 'is_active' => true, 'status' => 'available'])
                ->packages()->attach(Package::pluck('id'));
        }

        $this->travelTo(Carbon::parse('2026-10-28 10:00:00', 'UTC'));
        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD'])->save();
        $this->business->package()->associate(Package::where('key', 'premium')->sole())->save();
        $this->setUpSales();

        $this->dhaka      = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK']);
        $this->chittagong = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Chittagong', 'code' => 'CTG']);
        $support          = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Support Hours', 'unit' => 'Hour', 'sale_price' => '50.00']);
        $this->seat       = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Cloud Seat', 'unit' => 'Seat', 'sale_price' => '10.00']);
        $this->onboarding = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Onboarding', 'unit' => 'Session', 'sale_price' => '150.00']);
        $this->north      = SalesTeam::create(['workspace_id' => $this->business->id, 'name' => 'North']);

        foreach (['sales', 'crm', 'subscriptions'] as $app) {
            $this->postJson("/api/v1/apps/{$app}/activate")->assertOk();
        }

        $this->gold = $this->postJson('/api/v1/subscriptions/plans', [
            'code' => 'GOLD', 'name' => 'Gold', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active',
            'lines'  => [
                ['item_id' => $support->id, 'billing_model' => 'fixed', 'quantity' => '2', 'unit_price' => '50'],
                ['item_id' => $this->seat->id, 'billing_model' => 'per_unit', 'quantity' => '5', 'unit_price' => '10'],
            ],
            'addons' => [['item_id' => $this->onboarding->id, 'billing_model' => 'one_time', 'quantity' => '1', 'unit_price' => '150', 'discountable' => false]],
        ])->assertCreated()->json('data.id');
    }

    /** Uddin Traders' opportunity $name at Dhaka - 8 and 4 Cloud Seats, Onboarding and a set-up call - open, or won on 28 October: its id. */
    private function opportunity(string $name = 'Uddin Traders - seats', bool $won = true): int
    {
        $stage = $this->getJson('/api/v1/business-settings/crm')->json('data.pipelines.0.stages.0.id');
        $id    = $this->postJson(self::OPPORTUNITIES, [
            'name' => $name, 'contact_id' => $this->customer->id, 'stage_id' => $stage, 'expected_value' => '2400', 'currency' => 'USD', 'expected_close_date' => '2026-11-30',
            'location_id' => $this->dhaka->id, 'owner_id' => $this->user->id, 'sales_team_id' => $this->north->id,
            'interested_items' => [
                ['item_id' => $this->seat->id, 'quantity' => '8'], ['item_id' => $this->onboarding->id, 'quantity' => '1'],
                ['item_id' => $this->seat->id, 'quantity' => '4'], ['name' => 'Set-up call', 'quantity' => '1'],
            ],
        ])->assertCreated()->json('data.id');

        if ($won) {
            $this->postJson(self::OPPORTUNITIES."/{$id}/win", ['closed_on' => '2026-10-28'])->assertOk();
        }

        return $id;
    }

    /** A new subscription on Gold for $contactId (none: Uddin Traders) at $location (none: Dhaka), 12 seats and Onboarding, made from opportunity $opportunityId. */
    private function subscribe(?int $opportunityId, ?int $contactId = null, string $status = 'draft', ?Location $location = null, array $fields = []): TestResponse
    {
        return $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => $contactId ?? $this->customer->id, 'customer_plan_id' => $this->gold, 'plan_version' => 1, 'location_id' => ($location ?? $this->dhaka)->id,
            'start_date' => '2026-10-28', 'lines' => [['quantity' => null], ['quantity' => '12']], 'addons' => [['index' => 0]], 'invoice_method' => 'draft',
            'status' => $status, 'agreed' => true, 'opportunity_id' => $opportunityId, ...$fields,
        ]);
    }

    /** One who may use the business under $permissions - at $locations (null: every one). */
    private function member(array $permissions, ?array $locations = null): User
    {
        $user   = User::factory()->create();
        $member = $this->business->members()->create([
            'user_id' => $user->id, 'status' => 'active',
            'role_id' => $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => Permissions::expand($permissions)])->id,
            'location_access' => $locations === null ? WorkspaceMember::ALL_LOCATIONS : WorkspaceMember::SELECTED_LOCATIONS,
        ]);
        $member->locations()->sync($locations ?? []);

        return $user;
    }

    private function actions(int $opportunity): array
    {
        return $this->getJson(self::OPPORTUNITIES."/{$opportunity}")->assertOk()->json('data.actions');
    }

    /** The numbers of the subscriptions made from $opportunity, newest first, as its page lists them. */
    private function madeFrom(int $opportunity): array
    {
        return array_column($this->getJson(self::SUBSCRIPTIONS."?opportunity_id={$opportunity}")->assertOk()->json('data'), 'number');
    }

    public function test_create_subscription_is_offered_on_a_won_opportunity(): void
    {
        $open = $this->opportunity('Uddin Traders - open', won: false);
        $won  = $this->opportunity();
        $lost = $this->opportunity('Uddin Traders - lost', won: false);
        $this->postJson(self::OPPORTUNITIES."/{$lost}/lose", ['closed_on' => '2026-10-28', 'lost_reason_id' => $this->getJson(self::OPPORTUNITIES.'/options')->json('data.lost_reasons.0.id')])->assertOk();
        $archived = $this->opportunity('Uddin Traders - archived');
        $this->postJson(self::OPPORTUNITIES."/{$archived}/archive")->assertOk();

        $this->assertNotContains('create_subscription', $this->actions($open));
        $this->assertSame(['reopen', 'create_subscription', 'archive'], $this->actions($won));
        $this->assertSame(['reopen', 'archive'], $this->actions($lost));
        $this->assertSame(['restore'], $this->actions($archived));

        // Under Create Subscriptions: one who may only view subscriptions is not offered it.
        Sanctum::actingAs($this->member(['crm.opportunities.view', 'crm.records.all', 'subscriptions.subscriptions.view']));
        $this->assertSame([], $this->actions($won));
        Sanctum::actingAs($this->member(['crm.opportunities.view', 'crm.records.all', 'subscriptions.subscriptions.view', 'subscriptions.subscriptions.create']));
        $this->assertSame(['create_subscription'], $this->actions($won));

        // Reopened, it no longer is; Subscriptions turned off, none is.
        Sanctum::actingAs($this->user);
        $reopened = $this->opportunity('Uddin Traders - reopened');
        $this->postJson(self::OPPORTUNITIES."/{$reopened}/reopen")->assertOk();
        $this->assertNotContains('create_subscription', $this->actions($reopened));
        $this->postJson('/api/v1/apps/subscriptions/deactivate')->assertOk();
        $this->assertSame(['reopen', 'archive'], $this->actions($won));
    }

    public function test_the_form_starts_from_the_opportunity_and_the_subscription_keeps_it(): void
    {
        $won = $this->opportunity();

        // What the form starts from: its contact, location, owner, team, currency - and each item's quantity, the seats summed; the set-up call has no item.
        $this->getJson(self::SUBSCRIPTIONS."/options?opportunity_id={$won}")->assertOk()
            ->assertJsonPath('data.opportunity', [
                'id' => $won, 'name' => 'Uddin Traders - seats', 'currency' => 'USD', 'customer' => ['id' => $this->customer->id, 'name' => 'Uddin Traders'],
                'location_id' => $this->dhaka->id, 'salesperson_id' => $this->user->id, 'sales_team_id' => $this->north->id,
                'items' => [['item_id' => $this->seat->id, 'quantity' => '12.000'], ['item_id' => $this->onboarding->id, 'quantity' => '1.000']],
            ])
            ->assertJsonPath('data.source', null);

        // Saved, it keeps the opportunity, which stays won with its value its own - and makes as many as it needs, active ones too.
        $first = $this->subscribe($won)->assertCreated()->assertJsonPath('data.opportunity', ['id' => $won, 'name' => 'Uddin Traders - seats'])->json('data');
        $this->assertSame("Added subscription {$first['number']} for Uddin Traders on Gold (GOLD), as a draft, from opportunity \"Uddin Traders - seats\"", ActivityLog::query()->latest('id')->value('description'));
        $second = $this->subscribe($won, status: 'active')->assertCreated()->assertJsonPath('data.status', 'active')->json('data');
        $this->getJson(self::OPPORTUNITIES."/{$won}")->assertOk()->assertJsonPath('data.status', 'won')->assertJsonPath('data.expected_value', '2400.00');
        $this->assertSame([$second['number'], $first['number']], $this->madeFrom($won));
        $this->getJson(self::SUBSCRIPTIONS."/{$first['id']}")->assertOk()->assertJsonPath('data.opportunity', ['id' => $won, 'name' => 'Uddin Traders - seats']);

        // A quotation made from it: a subscription made from that keeps the opportunity too.
        $quotation = $this->draft('quotations', ['opportunity_id' => $won, 'location_id' => $this->dhaka->id]);
        $this->postJson("/api/v1/sales/quotations/{$quotation}/send")->assertOk();
        $third = $this->subscribe(null, fields: ['source_document_id' => $quotation])->assertCreated()
            ->assertJsonPath('data.opportunity', ['id' => $won, 'name' => 'Uddin Traders - seats'])
            ->json('data');
        $this->assertStringEndsWith(', as a draft, from quotation '.$this->getJson("/api/v1/sales/quotations/{$quotation}")->json('data.number'), ActivityLog::query()->latest('id')->value('description'));
        $this->assertSame([$third['number'], $second['number'], $first['number']], $this->madeFrom($won));

        // Not both; not another contact; not one open, lost, archived or another business's.
        $this->subscribe($won, fields: ['source_document_id' => $quotation])->assertUnprocessable()->assertJsonValidationErrors(['opportunity_id']);
        $karim = $this->business->contacts()->create(['name' => 'Karim Rahman', 'role' => 'customer']);
        $this->subscribe($won, $karim->id)->assertUnprocessable()
            ->assertJsonValidationErrors(['contact_id' => 'A subscription made from an opportunity is for its contact, Uddin Traders.']);
        $open = $this->opportunity('Uddin Traders - open', won: false);
        $this->subscribe($open)->assertUnprocessable()->assertJsonValidationErrors(['opportunity_id' => 'Mark this opportunity won before making a subscription from it.']);
        $this->getJson(self::SUBSCRIPTIONS."/options?opportunity_id={$open}")->assertOk()->assertJsonPath('data.opportunity', null);
        $lost = $this->opportunity('Uddin Traders - lost', won: false);
        $this->postJson(self::OPPORTUNITIES."/{$lost}/lose", ['closed_on' => '2026-10-28', 'lost_reason_id' => $this->getJson(self::OPPORTUNITIES.'/options')->json('data.lost_reasons.0.id')])->assertOk();
        $this->subscribe($lost)->assertUnprocessable()
            ->assertJsonValidationErrors(['opportunity_id' => 'This opportunity was lost. Reopen it and mark it won before making a subscription from it.']);
        $archived = $this->opportunity('Uddin Traders - archived');
        $this->postJson(self::OPPORTUNITIES."/{$archived}/archive")->assertOk();
        $this->subscribe($archived)->assertUnprocessable()->assertJsonValidationErrors(['opportunity_id' => 'This opportunity is archived. Restore it before making a subscription from it.']);
        $this->getJson(self::SUBSCRIPTIONS."/options?opportunity_id={$archived}")->assertOk()->assertJsonPath('data.opportunity', null);
        $elsewhere = CrmOpportunity::query()->findOrFail($won)->replicate()->forceFill(['workspace_id' => $this->businessOf(User::factory()->create())->id]);
        $elsewhere->save();
        $this->subscribe($elsewhere->id)->assertUnprocessable()->assertJsonValidationErrors(['opportunity_id' => 'Choose an opportunity you can see, while CRM is on.']);
        $this->postJson(self::SUBSCRIPTIONS, ['opportunity_id' => 'first'])->assertUnprocessable()->assertJsonValidationErrors(['opportunity_id']);
        $this->getJson(self::SUBSCRIPTIONS.'/options?opportunity_id=999999')->assertOk()->assertJsonPath('data.opportunity', null);
        $this->getJson(self::SUBSCRIPTIONS.'/options?opportunity_id=first')->assertUnprocessable()->assertJsonValidationErrors(['opportunity_id']);

        // One who may make subscriptions but not view opportunities: none to start from, nor named on the subscription.
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.view', 'subscriptions.subscriptions.create']));
        $this->getJson(self::SUBSCRIPTIONS."/options?opportunity_id={$won}")->assertOk()->assertJsonPath('data.opportunity', null);
        $this->subscribe($won)->assertUnprocessable()->assertJsonValidationErrors(['opportunity_id' => 'Choose an opportunity you can see, while CRM is on.']);
        $this->getJson(self::SUBSCRIPTIONS."/{$first['id']}")->assertOk()->assertJsonPath('data.opportunity', null);

        // One at Chittagong alone, who does not see Dhaka's opportunity: none to start from there either.
        Sanctum::actingAs($this->member(['crm.opportunities.view', 'crm.records.all', 'subscriptions.subscriptions.view', 'subscriptions.subscriptions.create'], [$this->chittagong->id]));
        $this->getJson(self::OPPORTUNITIES."/{$won}")->assertForbidden();
        $this->getJson(self::SUBSCRIPTIONS."/options?opportunity_id={$won}")->assertOk()->assertJsonPath('data.opportunity', null);
        $this->subscribe($won, location: $this->chittagong)->assertUnprocessable()->assertJsonValidationErrors(['opportunity_id' => 'Choose an opportunity you can see, while CRM is on.']);

        // One who sees it and makes subscriptions at Dhaka: the form starts from it, at Dhaka; its page lists those at Dhaka alone.
        CustomerSubscription::query()->whereKey($second['id'])->update(['location_id' => $this->chittagong->id]);
        Sanctum::actingAs($this->member(['crm.opportunities.view', 'crm.records.all', 'subscriptions.subscriptions.view', 'subscriptions.subscriptions.create'], [$this->dhaka->id]));
        $this->getJson(self::SUBSCRIPTIONS."/options?opportunity_id={$won}")->assertOk()->assertJsonPath('data.opportunity.location_id', $this->dhaka->id);
        $this->assertSame([$third['number'], $first['number']], $this->madeFrom($won));

        // CRM turned off: no opportunity named on it, none to start from.
        Sanctum::actingAs($this->user);
        $this->postJson('/api/v1/apps/crm/deactivate')->assertOk();
        $this->getJson(self::SUBSCRIPTIONS."/{$first['id']}")->assertOk()->assertJsonPath('data.opportunity', null);
        $this->getJson(self::SUBSCRIPTIONS."/options?opportunity_id={$won}")->assertOk()->assertJsonPath('data.opportunity', null);
        $this->subscribe($won)->assertUnprocessable()->assertJsonValidationErrors(['opportunity_id' => 'Choose an opportunity you can see, while CRM is on.']);
    }
}
