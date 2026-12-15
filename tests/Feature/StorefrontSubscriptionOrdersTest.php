<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\User\CustomerSubscription;
use App\Models\User\EcommerceOrder;
use App\Models\User\User;
use App\Models\User\WorkspaceMember;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ChecksOutAStore;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\RunsAStorefront;
use Tests\Concerns\SignsInStoreCustomers;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 20 Phase I4b: an online order and the subscription it bought, each
 * naming the other - the order's page and its customer's, the
 * subscription's - a plan bought reaching its customer once its subscription
 * is made and the order paid, never a service to perform; kept as it is on
 * the order, and on a confirmed one kept; the order cancelled, its
 * subscription left as it is. Tuesday 24 November 2026.
 */
class StorefrontSubscriptionOrdersTest extends TestCase
{
    use ChecksOutAStore;
    use OffersSalesLite;
    use RefreshDatabase;
    use RunsAStorefront;
    use SignsInStoreCustomers;
    use SignsIntoBusinesses;

    private const CATALOG = '/api/v1/ecommerce/catalog';

    private const ORDERS = '/api/v1/ecommerce/orders';

    private const PLANS = '/api/v1/subscriptions/plans';

    private const SUBSCRIPTIONS = '/api/v1/subscriptions/subscriptions';

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->travelTo('2026-11-24 10:00:00');
        $this->openStorefront([
            'Gold Membership' => ['type' => 'service'],
            'Onboarding Call' => ['type' => 'service', 'sale_price' => '30.00'],
            'Support Hours'   => ['type' => 'service', 'sale_price' => '50.00'],
            'Cloud Seat'      => ['type' => 'service', 'sale_price' => '10.00'],
            'Set-up'          => ['type' => 'service', 'sale_price' => '25.00'],
        ]);
        $this->setUpCheckout();

        Application::create(['app_key' => 'subscriptions', 'name' => 'Subscriptions', 'family_key' => 'subscriptions', 'edition' => 'full', 'category_id' => Application::where('app_key', 'ecommerce')->value('category_id'), 'sort_order' => 50, 'is_active' => true, 'status' => 'available'])
            ->packages()->attach(Package::pluck('id'));
        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();

        // Gold: Support Hours, 2 fixed at 50.00, and Cloud Seats, 5 at 10.00 each - 150.00 a month - and a 25.00 set-up fee once.
        $gold = $this->postJson(self::PLANS, [
            'code' => 'GOLD', 'name' => 'Gold', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active',
            'lines' => [
                ['item_id' => $this->items['Support Hours']->id, 'billing_model' => 'fixed', 'quantity' => '2', 'unit_price' => '50'],
                ['item_id' => $this->items['Cloud Seat']->id, 'billing_model' => 'per_unit', 'quantity' => '5', 'unit_price' => '10'],
                ['item_id' => $this->items['Set-up']->id, 'billing_model' => 'one_time', 'charge_kind' => 'setup', 'quantity' => '1', 'unit_price' => '25'],
            ],
        ])->assertCreated()->json('data');

        $this->sell('Gold Membership', ['sales_method' => 'subscription', 'customer_plan_id' => $gold['id']]);
        $this->sell('Onboarding Call', ['sales_method' => 'fixed_price']);
    }

    private function sell(string $name, array $fields): void
    {
        $this->putJson(self::CATALOG.'/'.$this->items[$name]->id, [
            'title' => $name, 'status' => 'published', 'visibility' => 'public', 'availability' => 'available', 'all_storefronts' => true, ...$fields,
        ])->assertOk();
    }

    /** An order for $products, placed by a guest - nothing to deliver, by bank transfer - for $total, and the owner signed in again: it and its key. */
    private function placed(array $products, string $total): array
    {
        // A new cart: the token a request before sent is not sent again.
        $this->flushHeaders();
        $key = $this->place($this->cartWith($products), $this->order($total, ['delivery' => null, 'shipping_method_id' => null]))->assertCreated()->json('data.key');
        Sanctum::actingAs($this->user);

        return [EcommerceOrder::query()->latest('id')->firstOrFail(), $key];
    }

    /** One who may use the business under $permissions, at every location. */
    private function member(array $permissions): User
    {
        $user = User::factory()->create();
        $this->business->members()->create([
            'user_id' => $user->id, 'status' => 'active', 'location_access' => WorkspaceMember::ALL_LOCATIONS,
            'role_id' => $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => Permissions::expand($permissions)])->id,
        ]);

        return $user;
    }

    private function lineOf(EcommerceOrder $order, string $title): int
    {
        return $order->lines()->where('title', $title)->value('id');
    }

    private function products(EcommerceOrder $order, array $lines)
    {
        return $this->putJson(self::ORDERS."/{$order->id}/products", ['lines' => $lines]);
    }

    public function test_each_page_names_the_other_and_a_paid_order_of_a_subscription_is_completed(): void
    {
        [$order, $key] = $this->placed(['gold-membership' => 1], '175.00');
        $gold          = $this->lineOf($order, 'Gold Membership');

        // Before its confirmation: the plan, its subscription to come - and no service to perform.
        $this->getJson(self::STORE."/orders/{$key}")->assertOk()
            ->assertJsonPath('data.subscriptions', [['title' => 'Gold Membership', 'plan' => 'Gold', 'number' => null, 'status' => null, 'next_billed_on' => null, 'ends_on' => null]])
            ->assertJsonPath('data.deliverables', []);
        $this->getJson(self::ORDERS."/{$order->id}")->assertOk()
            ->assertJsonPath('data.subscriptions', [['line_id' => $gold, 'title' => 'Gold Membership', 'plan' => 'Gold (GOLD)', 'made' => false, 'subscription' => null]])
            ->assertJsonPath('data.deliverables', []);
        $this->postJson(self::ORDERS."/{$order->id}/lines/{$gold}/perform", ['performed_on' => '2026-11-24'])->assertStatus(409)
            ->assertJsonPath('message', 'Gold Membership is a subscription, made as its order is confirmed: there is nothing to perform.');

        // Paid by bank transfer: confirmed, its subscription made - and, nothing else to it, fulfilled and completed.
        $this->postJson(self::ORDERS."/{$order->id}/payments", ['amount' => '175.00', 'payment_date' => '2026-11-24', 'reference' => 'TRX-1001'])->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.payment_status', 'paid')
            ->assertJsonPath('data.fulfilment_status', 'fulfilled');
        $subscription = CustomerSubscription::sole();
        $this->assertSame(['SUB-00001', 'active', $order->id], [$subscription->number, $subscription->status, $subscription->ecommerce_order_id]);

        $this->getJson(self::ORDERS."/{$order->id}")->assertOk()
            ->assertJsonPath('data.subscriptions.0.made', true)
            ->assertJsonPath('data.subscriptions.0.subscription', ['id' => $subscription->id, 'number' => 'SUB-00001', 'status' => 'active', 'dunning' => $subscription->dunning])
            ->assertJsonPath('data.deliverables', []);
        $this->getJson(self::STORE."/orders/{$key}")->assertOk()
            ->assertJsonPath('data.subscriptions', [['title' => 'Gold Membership', 'plan' => 'Gold', 'number' => 'SUB-00001', 'status' => 'active', 'next_billed_on' => '2026-12-24', 'ends_on' => null]]);
        $this->getJson(self::SUBSCRIPTIONS."/{$subscription->id}")->assertOk()
            ->assertJsonPath('data.ecommerce_order', ['id' => $order->id, 'number' => 'EC-00001']);

        // Its cancellation scheduled at its period's end: still running, its customer told when it ends - not billed again.
        $this->postJson(self::SUBSCRIPTIONS."/{$subscription->id}/cancellation", ['when' => 'period_end', 'reason' => 'Moving on.', 'requested_by' => 'customer'])->assertOk();
        $ends = CustomerSubscription::sole()->cancels_on->toDateString();
        $this->getJson(self::STORE."/orders/{$key}")->assertOk()
            ->assertJsonPath('data.subscriptions.0.status', 'cancellation_scheduled')
            ->assertJsonPath('data.subscriptions.0.ends_on', $ends)
            ->assertJsonPath('data.subscriptions.0.next_billed_on', null);

        // Who may not see the other: the order's subscription made, not named; the subscription's order not named.
        Sanctum::actingAs($this->member(['ecommerce.orders.view']));
        $this->getJson(self::ORDERS."/{$order->id}")->assertOk()
            ->assertJsonPath('data.subscriptions.0.made', true)
            ->assertJsonPath('data.subscriptions.0.subscription', null);
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.view']));
        $this->getJson(self::SUBSCRIPTIONS."/{$subscription->id}")->assertOk()
            ->assertJsonPath('data.number', 'SUB-00001')
            ->assertJsonPath('data.ecommerce_order', null);
    }

    public function test_a_subscription_bought_keeps_its_quantity_stays_on_its_confirmed_order_and_outlives_its_cancellation(): void
    {
        [$order, $key] = $this->placed(['gold-membership' => 1, 'onboarding-call' => 1], '205.00');
        $gold          = $this->lineOf($order, 'Gold Membership');
        $call          = $this->lineOf($order, 'Onboarding Call');

        // Before its confirmation: kept at one, or taken out.
        $this->products($order, [['id' => $gold, 'quantity' => 2], ['id' => $call, 'quantity' => 1]])->assertStatus(409)
            ->assertJsonPath('message', 'Gold Membership is a subscription, bought one at a time: keep its quantity, or take it out.');

        // Confirmed, not paid: its subscription made, the order still to fulfil.
        $this->postJson(self::ORDERS."/{$order->id}/confirm")->assertOk()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.fulfilment_status', 'unfulfilled')
            ->assertJsonPath('data.subscriptions.0.subscription.number', 'SUB-00001');

        // Once confirmed, it stays on the order as it is.
        $this->products($order, [['id' => $call, 'quantity' => 1]])->assertStatus(409)
            ->assertJsonPath('message', 'Gold Membership became a subscription as order EC-00001 was confirmed: it stays on the order. End the subscription on its page if it is not wanted.');
        $this->products($order, [['id' => $gold, 'quantity' => 2], ['id' => $call, 'quantity' => 1]])->assertStatus(409)
            ->assertJsonPath('message', 'Gold Membership is a subscription, bought one at a time: keep its quantity.');
        $this->products($order, [['id' => $gold, 'quantity' => 1], ['id' => $call, 'quantity' => 2]])->assertOk()
            ->assertJsonPath('data.totals.grand_total', '235.00');

        // Cancelled: its subscription left as it is, both pages still naming it.
        $this->postJson(self::ORDERS."/{$order->id}/cancel", ['reason' => 'Never paid.'])->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.subscriptions.0.subscription.status', 'active');
        $this->assertSame('active', CustomerSubscription::sole()->status);
        $this->getJson(self::STORE."/orders/{$key}")->assertOk()
            ->assertJsonPath('data.subscriptions.0.number', 'SUB-00001')
            ->assertJsonPath('data.subscriptions.0.status', 'active');

        // Before its confirmation, taken out; and an order cancelled before it was confirmed made none, shows none.
        [$second] = $this->placed(['gold-membership' => 1, 'onboarding-call' => 1], '205.00');
        $this->products($second, [['id' => $this->lineOf($second, 'Onboarding Call'), 'quantity' => 1]])->assertOk()
            ->assertJsonPath('data.totals.grand_total', '30.00')
            ->assertJsonPath('data.subscriptions', []);
        [$third, $thirdKey] = $this->placed(['gold-membership' => 1], '175.00');
        $this->postJson(self::ORDERS."/{$third->id}/cancel", ['reason' => 'Ordered twice.'])->assertOk()
            ->assertJsonPath('data.subscriptions.0.made', false);
        $this->getJson(self::STORE."/orders/{$thirdKey}")->assertOk()->assertJsonPath('data.subscriptions', []);
        $this->assertSame(1, CustomerSubscription::count());
    }
}
