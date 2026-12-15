<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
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
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\MakesSalesDocuments;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 20 Phase I2b: quotations and sales orders becoming subscriptions -
 * Create Subscription offered on a quotation once sent and on a confirmed
 * order, under Create Subscriptions while Subscriptions is on; the form's
 * options carrying the document's customer, location, reference,
 * salesperson, team and items; the subscription keeping it - a quotation
 * converted, an order as it was - and each page linking the other.
 * Wednesday 28 October 2026.
 */
class CustomerSubscriptionsFromDocumentsTest extends TestCase
{
    use MakesSalesDocuments;
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const SUBSCRIPTIONS = '/api/v1/subscriptions/subscriptions';

    private User $user;

    private Workspace $business;

    private Location $dhaka;

    private Location $chittagong;

    private Item $support;

    private Item $seat;

    private Item $onboarding;

    private SalesTeam $north;

    /** Gold: Support Hours, 2 fixed at 50.00, and Cloud Seats, 5 at 10.00 each; add-ons Onboarding (once) and Extra Support. */
    private int $gold;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Mail::fake();
        // Gotenberg, which draws the PDFs, answers with a stand-in.
        Http::fake(['*/forms/chromium/convert/html' => Http::response('%PDF-1.7 fake', 200)]);

        $this->offerSalesLite();
        $category = Application::sole()->category_id;

        foreach (['sales' => 10, 'subscriptions' => 50] as $key => $sort) {
            Application::create(['app_key' => $key, 'name' => ucfirst($key), 'family_key' => $key, 'edition' => 'full', 'category_id' => $category, 'sort_order' => $sort, 'is_active' => true, 'status' => 'available'])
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
        $this->support    = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Support Hours', 'unit' => 'Hour', 'sale_price' => '50.00']);
        $this->seat       = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Cloud Seat', 'unit' => 'Seat', 'sale_price' => '10.00']);
        $this->onboarding = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Onboarding', 'unit' => 'Session', 'sale_price' => '150.00']);
        $this->north      = SalesTeam::create(['workspace_id' => $this->business->id, 'name' => 'North']);

        $this->postJson('/api/v1/apps/sales/activate')->assertOk();
        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();

        $this->gold = $this->postJson('/api/v1/subscriptions/plans', [
            'code' => 'GOLD', 'name' => 'Gold', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active',
            'lines'  => [
                ['item_id' => $this->support->id, 'billing_model' => 'fixed', 'quantity' => '2', 'unit_price' => '50'],
                ['item_id' => $this->seat->id, 'billing_model' => 'per_unit', 'quantity' => '5', 'unit_price' => '10'],
            ],
            'addons' => [
                ['item_id' => $this->onboarding->id, 'billing_model' => 'one_time', 'quantity' => '1', 'unit_price' => '150', 'discountable' => false],
                ['item_id' => $this->support->id, 'description' => 'Extra Support', 'billing_model' => 'per_unit', 'quantity' => '1', 'unit_price' => '20'],
            ],
        ])->assertCreated()->json('data.id');
    }

    /** Uddin Traders' document of $kind at Dhaka - 8 and 4 Cloud Seats, Onboarding and a delivery - its id. */
    private function document(string $kind, array $fields = []): int
    {
        return $this->draft($kind, [
            'location_id' => $this->dhaka->id, 'customer_reference' => 'PO-77', 'salesperson_id' => $this->user->id, 'sales_team_id' => $this->north->id,
            'lines'       => [
                ['item_id' => $this->seat->id, 'name' => 'Cloud Seat', 'quantity' => '8', 'unit' => 'Seat', 'unit_price' => '10.00'],
                ['item_id' => $this->onboarding->id, 'name' => 'Onboarding', 'quantity' => '1', 'unit' => 'Session', 'unit_price' => '150.00'],
                ['item_id' => $this->seat->id, 'name' => 'Cloud Seat', 'description' => 'For the new office', 'quantity' => '4', 'unit' => 'Seat', 'unit_price' => '10.00'],
                ['name' => 'Delivery', 'quantity' => '1', 'unit_price' => '25.00'],
            ],
            ...$fields,
        ]);
    }

    /** A quotation marked sent - its id. */
    private function sentQuotation(array $fields = []): int
    {
        $id = $this->document('quotations', $fields);
        $this->postJson("/api/v1/sales/quotations/{$id}/send")->assertOk();

        return $id;
    }

    /** A new subscription on Gold for $contactId at $location (none: Dhaka), its seats and Onboarding as the document holds them, made from $documentId. */
    private function subscribe(?int $documentId, ?int $contactId = null, string $status = 'draft', ?Location $location = null): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => $contactId ?? $this->customer->id, 'customer_plan_id' => $this->gold, 'plan_version' => 1, 'location_id' => ($location ?? $this->dhaka)->id,
            'start_date' => '2026-10-28', 'lines' => [['quantity' => null], ['quantity' => '12']], 'addons' => [['index' => 0]], 'invoice_method' => 'draft',
            'status' => $status, 'agreed' => true, 'source_document_id' => $documentId,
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

    private function actions(string $kind, int $id): array
    {
        return $this->getJson("/api/v1/sales/{$kind}/{$id}")->assertOk()->json('data.actions');
    }

    public function test_create_subscription_is_offered_on_a_quotation_once_sent_and_on_a_confirmed_order(): void
    {
        $draft    = $this->document('quotations');
        $sent     = $this->sentQuotation();
        $accepted = $this->sentQuotation();
        $this->postJson("/api/v1/sales/quotations/{$accepted}/accept")->assertOk();
        $rejected = $this->sentQuotation();
        $this->postJson("/api/v1/sales/quotations/{$rejected}/reject", ['reason' => 'Too dear'])->assertOk();
        $proforma = $this->document('proformas');
        $this->postJson("/api/v1/sales/proformas/{$proforma}/send")->assertOk();
        $order    = $this->document('orders');

        $this->assertNotContains('create_subscription', $this->actions('quotations', $draft));
        $this->assertContains('create_subscription', $this->actions('quotations', $sent));
        $this->assertContains('create_subscription', $this->actions('quotations', $accepted));
        $this->assertNotContains('create_subscription', $this->actions('quotations', $rejected));
        $this->assertNotContains('create_subscription', $this->actions('proformas', $proforma));
        $this->assertNotContains('create_subscription', $this->actions('orders', $order));

        $this->postJson("/api/v1/sales/orders/{$order}/confirm")->assertOk();
        $this->assertContains('create_subscription', $this->actions('orders', $order));

        // Past its expiry it still may, as it may still be converted - a draft past it may not.
        $this->travelTo(Carbon::parse('2026-11-30 10:00:00', 'UTC'));
        $this->assertSame('expired', $this->getJson("/api/v1/sales/quotations/{$sent}")->json('data.status'));
        $this->assertContains('create_subscription', $this->actions('quotations', $sent));
        $this->assertNotContains('create_subscription', $this->actions('quotations', $draft));
        $this->travelTo(Carbon::parse('2026-10-28 10:00:00', 'UTC'));

        // Under Create Subscriptions: one who may only view subscriptions is not offered it.
        Sanctum::actingAs($this->member(['sales.quotations.view', 'sales.orders.view', 'subscriptions.subscriptions.view']));
        $this->assertNotContains('create_subscription', $this->actions('quotations', $sent));
        $this->assertNotContains('create_subscription', $this->actions('orders', $order));

        Sanctum::actingAs($this->member(['sales.quotations.view', 'sales.orders.view', 'subscriptions.subscriptions.view', 'subscriptions.subscriptions.create']));
        $this->assertContains('create_subscription', $this->actions('quotations', $sent));

        // Subscriptions turned off: none offered.
        Sanctum::actingAs($this->user);
        $this->postJson('/api/v1/apps/subscriptions/deactivate')->assertOk();
        $this->assertNotContains('create_subscription', $this->actions('quotations', $sent));
        $this->assertNotContains('create_subscription', $this->actions('orders', $order));
    }

    public function test_the_form_starts_from_the_document_and_the_subscription_keeps_it(): void
    {
        $quotation = $this->sentQuotation();
        $number    = $this->getJson("/api/v1/sales/quotations/{$quotation}")->json('data.number');

        // What the form starts from: the quotation's customer, location, reference, salesperson, team - and each item's quantity, the seats summed.
        $this->getJson(self::SUBSCRIPTIONS."/options?document_id={$quotation}")->assertOk()
            ->assertJsonPath('data.source', [
                'id' => $quotation, 'kind' => 'quotations', 'label' => 'Quotation', 'number' => $number, 'currency' => 'USD',
                'customer' => ['id' => $this->customer->id, 'name' => 'Uddin Traders'], 'location_id' => $this->dhaka->id, 'customer_reference' => 'PO-77',
                'salesperson_id' => $this->user->id, 'sales_team_id' => $this->north->id,
                'items' => [['item_id' => $this->seat->id, 'quantity' => '12.000'], ['item_id' => $this->onboarding->id, 'quantity' => '1.000']],
            ])
            ->assertJsonPath('data.customer', null);

        // The plan's lines and add-ons name their items, to be matched to the quotation's.
        $this->getJson("/api/v1/subscriptions/plans/{$this->gold}/versions/1")->assertOk()
            ->assertJsonPath('data.lines.*.item_id', [$this->support->id, $this->seat->id])
            ->assertJsonPath('data.addons.*.item_id', [$this->onboarding->id, $this->support->id]);

        // Saved, it keeps the quotation, which is converted - and each page names the other.
        $made = $this->subscribe($quotation)->assertCreated()
            ->assertJsonPath('data.source', ['id' => $quotation, 'kind' => 'quotations', 'label' => 'Quotation', 'number' => $number, 'currency' => 'USD'])
            ->json('data');
        $this->assertSame("Added subscription {$made['number']} for Uddin Traders on Gold (GOLD), as a draft, from quotation {$number}", ActivityLog::query()->latest('id')->value('description'));

        $this->getJson("/api/v1/sales/quotations/{$quotation}")->assertOk()
            ->assertJsonPath('data.status', 'converted')
            ->assertJsonPath('data.subscriptions', [['id' => $made['id'], 'number' => $made['number']]])
            ->assertJsonPath('data.conversions', []);
        $this->assertNotContains('create_subscription', $this->actions('quotations', $quotation));
        $this->getJson(self::SUBSCRIPTIONS."/options?document_id={$quotation}")->assertOk()->assertJsonPath('data.source', null);

        // Converted, it makes no other.
        $this->subscribe($quotation)->assertUnprocessable()->assertJsonValidationErrors([
            'source_document_id' => "Quotation {$number} cannot become a subscription: a quotation does once sent, until it is converted, rejected or cancelled; a sales order once confirmed.",
        ]);

        // A confirmed order makes as many as it needs, and stays as it is - active ones too.
        $order       = $this->document('orders');
        $this->postJson("/api/v1/sales/orders/{$order}/confirm")->assertOk();
        $orderNumber = $this->getJson("/api/v1/sales/orders/{$order}")->json('data.number');
        $first       = $this->subscribe($order, status: 'active')->assertCreated()->assertJsonPath('data.status', 'active')->json('data');
        $second      = $this->subscribe($order)->assertCreated()->json('data');
        $this->assertSame("Added subscription {$second['number']} for Uddin Traders on Gold (GOLD), as a draft, from sales order {$orderNumber}", ActivityLog::query()->latest('id')->value('description'));
        $this->getJson("/api/v1/sales/orders/{$order}")->assertOk()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.subscriptions', [['id' => $first['id'], 'number' => $first['number']], ['id' => $second['id'], 'number' => $second['number']]]);

        // Not its customer's, not one that offers it, not one of the business's quotations or orders.
        $karim = $this->business->contacts()->create(['name' => 'Karim Rahman', 'role' => 'customer']);
        $this->subscribe($order, $karim->id)->assertUnprocessable()
            ->assertJsonValidationErrors(['contact_id' => "A subscription made from sales order {$orderNumber} is for its customer, Uddin Traders."]);
        $this->subscribe($this->document('quotations'))->assertUnprocessable()
            ->assertJsonValidationErrors(['source_document_id' => 'Quotation (draft) cannot become a subscription: a quotation does once sent, until it is converted, rejected or cancelled; a sales order once confirmed.']);
        $this->subscribe($this->issuedInvoice(['location_id' => $this->dhaka->id]))->assertUnprocessable()->assertJsonValidationErrors(['source_document_id' => 'Choose one of your quotations or sales orders.']);
        $elsewhere = $this->businessOf(User::factory()->create())->salesDocuments()->create(['type' => 'quotation', 'status' => 'sent', 'number' => 'QT-00009', 'document_date' => '2026-10-28', 'currency' => 'USD']);
        $this->subscribe($elsewhere->id)->assertUnprocessable()->assertJsonValidationErrors(['source_document_id' => 'Choose one of your quotations or sales orders.']);
        $this->postJson(self::SUBSCRIPTIONS, ['source_document_id' => 'QT-1'])->assertUnprocessable()->assertJsonValidationErrors(['source_document_id']);
        $this->getJson(self::SUBSCRIPTIONS."/options?document_id={$this->document('quotations')}")->assertOk()->assertJsonPath('data.source', null);
        $this->getJson(self::SUBSCRIPTIONS.'/options?document_id=999999')->assertOk()->assertJsonPath('data.source', null);
        $this->getJson(self::SUBSCRIPTIONS.'/options?document_id=first')->assertUnprocessable()->assertJsonValidationErrors(['document_id']);

        // One who may make subscriptions but not see quotations: no quotation to start from, nor named on the subscription.
        $another = $this->sentQuotation();
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.view', 'subscriptions.subscriptions.create']));
        $this->getJson(self::SUBSCRIPTIONS."/options?document_id={$another}")->assertOk()->assertJsonPath('data.source', null);
        $this->subscribe($another)->assertUnprocessable()->assertJsonValidationErrors(['source_document_id' => 'Choose one of your quotations or sales orders.']);
        $this->getJson(self::SUBSCRIPTIONS."/{$made['id']}")->assertOk()->assertJsonPath('data.source', null);

        // One at Chittagong alone, who may not open Dhaka's quotation: none to start from there either.
        Sanctum::actingAs($this->member(['sales.quotations.view', 'subscriptions.subscriptions.view', 'subscriptions.subscriptions.create'], [$this->chittagong->id]));
        $this->getJson("/api/v1/sales/quotations/{$another}")->assertForbidden();
        $this->getJson(self::SUBSCRIPTIONS."/options?document_id={$another}")->assertOk()->assertJsonPath('data.source', null);
        $this->subscribe($another, location: $this->chittagong)->assertUnprocessable()->assertJsonValidationErrors(['source_document_id' => 'Choose one of your quotations or sales orders.']);

        // One who sees quotations but not subscriptions: none named on it; one at Dhaka alone: the order's there, not one moved to Chittagong.
        Sanctum::actingAs($this->member(['sales.quotations.view', 'sales.orders.view']));
        $this->getJson("/api/v1/sales/quotations/{$quotation}")->assertOk()->assertJsonPath('data.subscriptions', []);
        CustomerSubscription::query()->whereKey($second['id'])->update(['location_id' => $this->chittagong->id]);
        Sanctum::actingAs($this->member(['sales.quotations.view', 'sales.orders.view', 'subscriptions.subscriptions.view'], [$this->dhaka->id]));
        $this->getJson("/api/v1/sales/orders/{$order}")->assertOk()->assertJsonPath('data.subscriptions', [['id' => $first['id'], 'number' => $first['number']]]);

        // Subscriptions turned off, its records are still named where they were made from.
        Sanctum::actingAs($this->user);
        $this->postJson('/api/v1/apps/subscriptions/deactivate')->assertOk();
        $this->getJson("/api/v1/sales/quotations/{$quotation}")->assertOk()->assertJsonPath('data.subscriptions', [['id' => $made['id'], 'number' => $made['number']]]);
    }
}
