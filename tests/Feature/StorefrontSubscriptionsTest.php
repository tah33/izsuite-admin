<?php

namespace Tests\Feature;

use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\Billing\Package;
use App\Models\User\CatalogProduct;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\EcommerceOrder;
use App\Models\User\EcommerceOrderLine;
use App\Models\User\SalesDocument;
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
 * Doc 20 Phase I4a: subscriptions bought at the storefront - a catalog
 * product sold By Subscription to an active plan billed in advance without
 * a trial, on a service item; the store showing its plan and taking it once
 * a cart at its first payment, a period and its one-time charges; and the
 * order's confirmation making the subscription, active from that day, its
 * first period billed by the order's invoice and the schedule billing the
 * next. Tuesday 24 November 2026.
 */
class StorefrontSubscriptionsTest extends TestCase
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

    /** Gold: Support Hours, 2 fixed at 50.00, and Cloud Seats, 5 at 10.00 each - 150.00 a month - and a 25.00 set-up fee once. */
    private array $gold;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->travelTo('2026-11-24 10:00:00');
        $this->openStorefront([
            'Gold Membership' => ['type' => 'service'],
            'Ceramic Mug'     => ['sale_price' => '8.00'],
            'Support Hours'   => ['type' => 'service', 'sale_price' => '50.00'],
            'Cloud Seat'      => ['type' => 'service', 'sale_price' => '10.00'],
            'Set-up'          => ['type' => 'service', 'sale_price' => '25.00'],
        ]);
        $this->setUpCheckout();

        Application::create(['app_key' => 'subscriptions', 'name' => 'Subscriptions', 'family_key' => 'subscriptions', 'edition' => 'full', 'category_id' => Application::where('app_key', 'ecommerce')->value('category_id'), 'sort_order' => 50, 'is_active' => true, 'status' => 'available'])
            ->packages()->attach(Package::pluck('id'));
        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();

        $this->gold = $this->plan();
    }

    /** A plan, Gold unless $fields say otherwise: its fields. */
    private function plan(array $fields = []): array
    {
        return $this->postJson(self::PLANS, [
            'code' => 'GOLD', 'name' => 'Gold', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active',
            'lines' => [
                ['item_id' => $this->items['Support Hours']->id, 'billing_model' => 'fixed', 'quantity' => '2', 'unit_price' => '50'],
                ['item_id' => $this->items['Cloud Seat']->id, 'billing_model' => 'per_unit', 'quantity' => '5', 'unit_price' => '10'],
                ['item_id' => $this->items['Set-up']->id, 'billing_model' => 'one_time', 'charge_kind' => 'setup', 'quantity' => '1', 'unit_price' => '25'],
            ],
            ...$fields,
        ])->assertCreated()->json('data');
    }

    /** $name's catalog product saved as the form sends it - by subscription to Gold, unless $fields say otherwise. */
    private function sell(string $name, array $fields = [])
    {
        return $this->putJson(self::CATALOG.'/'.$this->items[$name]->id, [
            'title' => $name, 'status' => 'published', 'visibility' => 'public', 'availability' => 'available', 'all_storefronts' => true,
            'sales_method' => 'subscription', 'customer_plan_id' => $this->gold['id'],
            ...$fields,
        ]);
    }

    /** An order for $products, placed by a guest - nothing to deliver, by bank transfer - for $total, and the owner signed in again. */
    private function placed(array $products, string $total): EcommerceOrder
    {
        // A new cart: the token a request before sent is not sent again.
        $this->flushHeaders();
        $this->place($this->cartWith($products), $this->order($total, ['delivery' => null, 'shipping_method_id' => null]))->assertCreated();
        Sanctum::actingAs($this->user);

        return EcommerceOrder::query()->latest('id')->firstOrFail();
    }

    public function test_a_plan_sold_online_is_bought_at_checkout_and_its_order_s_confirmation_makes_the_subscription(): void
    {
        // The form offers the plans it may sell, with what each comes to.
        $this->getJson(self::CATALOG.'/'.$this->items['Gold Membership']->id)->assertOk()
            ->assertJsonPath('data.plans', [[
                'id' => $this->gold['id'], 'name' => 'Gold', 'code' => 'GOLD', 'currency' => 'USD', 'amount' => '150.00', 'one_time_amount' => '25.00',
                'interval_count' => 1, 'interval_unit' => 'month', 'usage' => false, 'refusal' => null,
            ]]);
        $this->sell('Gold Membership')->assertOk()
            ->assertJsonPath('data.product.sales_method', 'subscription')
            ->assertJsonPath('data.product.customer_plan_id', $this->gold['id']);
        $this->assertTrue(ActivityLog::where('description', 'Put the item "Gold Membership" in the catalog as "Gold Membership"')->exists());

        // The store shows its plan: a period's price, how often, and its one-time charges.
        $this->getJson(self::STORE.'/products/gold-membership')->assertOk()
            ->assertJsonPath('data.sales_method', 'subscription')
            ->assertJsonPath('data.plan', ['name' => 'Gold', 'price' => '150.00', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'usage' => false, 'one_time' => '25.00']);
        $card = collect($this->getJson(self::STORE.'/products')->assertOk()->json('data'))->firstWhere('slug', 'gold-membership');
        $this->assertSame(['price' => '150.00', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'usage' => false], $card['plan']);

        // Bought once a cart, at its first payment: a month and its set-up fee.
        $added = $this->postJson(self::STORE.'/cart/lines', ['product' => 'gold-membership', 'quantity' => 1])->assertCreated()
            ->assertJsonPath('data.lines.0.unit_price', '175.00')
            ->assertJsonPath('data.lines.0.amount', '175.00')
            ->assertJsonPath('data.lines.0.plan.name', 'Gold')
            ->assertJsonPath('data.grand_total', '175.00');
        $token = $added->json('data.token');
        $line  = $added->json('data.lines.0.id');
        $cart  = ['X-Cart-Token' => $token];
        $this->withHeaders($cart)->postJson(self::STORE.'/cart/lines', ['product' => 'gold-membership', 'quantity' => 1])->assertUnprocessable()
            ->assertJsonValidationErrors(['quantity' => 'This subscription is in your cart already.']);
        $this->withHeaders($cart)->putJson(self::STORE."/cart/lines/{$line}", ['quantity' => 2])->assertUnprocessable()
            ->assertJsonValidationErrors(['quantity' => 'A subscription is bought one at a time.']);
        $this->flushHeaders()->postJson(self::STORE.'/cart/lines', ['product' => 'gold-membership', 'quantity' => 2])->assertUnprocessable()
            ->assertJsonValidationErrors(['quantity' => 'A subscription is bought one at a time.']);

        // Placed: its line keeps the plan and version bought.
        $this->place($token, $this->order('175.00', ['delivery' => null, 'shipping_method_id' => null]))->assertCreated();
        Sanctum::actingAs($this->user);
        $order = EcommerceOrder::sole();
        $bought = $order->lines->sole();
        $this->assertSame([$this->gold['id'], 1, 'plan', '175.00', false], [$bought->customer_plan_id, $bought->plan_version, $bought->price_source, (string) $bought->unit_price, (bool) $bought->shipped]);

        // Confirmed: no price is pointed out as changed - and the subscription is made.
        $this->getJson(self::ORDERS."/{$order->id}/confirmation")->assertOk()->assertJsonPath('data.ready', true)->assertJsonPath('data.prices', []);
        $this->postJson(self::ORDERS."/{$order->id}/confirm")->assertOk();

        $invoice      = SalesDocument::sole();
        $subscription = CustomerSubscription::sole();
        $this->assertSame(['175.00', 'Gold Membership'], [(string) $invoice->grand_total, $invoice->lines->sole()->name]);
        $this->assertSame(
            ['SUB-00001', 'active', $order->contact_id, $this->gold['id'], 1, $order->location_id, $order->id, 'USD', '150.00', 'order', 'Bought online in order EC-00001.'],
            [$subscription->number, $subscription->status, $subscription->contact_id, $subscription->customer_plan_id, $subscription->plan_version, $subscription->location_id, $subscription->ecommerce_order_id, $subscription->currency, (string) $subscription->amount, $subscription->activation_source, $subscription->agreement],
        );
        $this->assertSame(['2026-11-24', '2026-11-24', '2026-12-24'], [$subscription->start_date->toDateString(), $subscription->anchor_date->toDateString(), $subscription->next_invoice_date->toDateString()]);
        $this->assertSame([['Support Hours', '2.000'], ['Cloud Seat', '5.000'], ['Set-up', '1.000']], $subscription->lines->map(fn ($line) => [$line->item->name, (string) $line->quantity])->all());
        $this->assertSame($this->user->id, $subscription->activated_by);

        // Its first period billed by the order's invoice.
        $first = CustomerSubscriptionPeriod::sole();
        $this->assertSame([0, 'invoiced', $invoice->id, 'issued', '2026-11-24', '2026-12-23'], [$first->sequence, $first->status, $first->sales_document_id, $first->sent_as, $first->starts_on->toDateString(), $first->ends_on->toDateString()]);
        $this->assertTrue(ActivityLog::where('description', 'Added subscription SUB-00001 for Karim Rahman on Gold (GOLD), active, bought online in order EC-00001')->where('user_id', $this->user->id)->exists());
        $this->getJson('/api/v1/subscriptions/subscriptions/'.$subscription->id)->assertOk()->assertJsonPath('data.status', 'active');

        // The schedule bills from the next: a month on, without the set-up fee.
        $this->travelTo('2026-12-24 01:00:00');
        $this->app['auth']->forgetGuards();
        $this->artisan('customer-subscriptions:invoice')->expectsOutput('Billed 1 period.')->assertSuccessful();
        $second = CustomerSubscriptionPeriod::where('sequence', 1)->sole();
        $this->assertSame(['invoiced', '150.00'], [$second->status, (string) $second->invoice->grand_total]);
        $this->assertSame(['Support Hours', 'Cloud Seat'], $second->invoice->lines->pluck('name')->all());
    }

    public function test_what_a_plan_sold_online_must_be(): void
    {
        $support = $this->items['Ceramic Mug']->id;

        // A service item, an existing plan of the business, sold online: active, billed in advance, without a trial.
        $this->sell('Ceramic Mug')->assertUnprocessable()
            ->assertJsonValidationErrors(['sales_method' => 'A plan is sold on a service item - nothing is delivered. Choose another way to sell this one.']);
        $this->sell('Gold Membership', ['customer_plan_id' => null])->assertUnprocessable()->assertJsonValidationErrors(['customer_plan_id' => 'Choose the plan it sells.']);
        $this->sell('Gold Membership', ['customer_plan_id' => 999999])->assertUnprocessable()->assertJsonValidationErrors(['customer_plan_id' => 'Choose the plan it sells.']);

        $arrears = $this->plan(['code' => 'LATE', 'name' => 'Late', 'timing' => 'arrears']);
        $trial   = $this->plan(['code' => 'TRY', 'name' => 'Trial', 'trial_days' => 14]);
        $draft   = $this->plan(['code' => 'SOON', 'name' => 'Soon', 'status' => 'draft']);
        $this->sell('Gold Membership', ['customer_plan_id' => $arrears['id']])->assertUnprocessable()
            ->assertJsonValidationErrors(['customer_plan_id' => 'Late is billed in arrears: a plan sold online is paid for as it is bought.']);
        $this->sell('Gold Membership', ['customer_plan_id' => $trial['id']])->assertUnprocessable()
            ->assertJsonValidationErrors(['customer_plan_id' => 'Trial starts with a trial, which checkout cannot take: sell a plan without one.']);
        $this->sell('Gold Membership', ['customer_plan_id' => $draft['id']])->assertUnprocessable()
            ->assertJsonValidationErrors(['customer_plan_id' => 'Soon is not active: only an active plan is sold online.']);

        // The form offers only those sold online.
        $this->assertSame(['Gold'], array_column($this->getJson(self::CATALOG.'/'.$this->items['Gold Membership']->id)->json('data.plans'), 'name'));

        // Sold by subscription, it takes no options.
        $this->sell('Gold Membership')->assertOk();
        $this->putJson(self::CATALOG.'/'.$this->items['Gold Membership']->id.'/variants', ['options' => [['name' => 'Size', 'values' => ['S', 'M']]], 'variants' => []])
            ->assertUnprocessable()->assertJsonValidationErrors(['options' => 'A product sold by subscription has no options. Sell it another way to give it options.']);
        $this->assertNotNull($support);
    }

    public function test_a_plan_no_longer_sold_online_is_unavailable_and_an_order_for_it_waits_for_subscriptions(): void
    {
        $this->sell('Gold Membership')->assertOk();
        $token = $this->cartWith(['gold-membership' => 1]);

        // Its plan made inactive: the store shows no plan, a cart cannot take it, and the cart's line is unavailable.
        $this->postJson(self::PLANS."/{$this->gold['id']}/status", ['status' => 'inactive'])->assertOk();
        $this->getJson(self::STORE.'/products/gold-membership')->assertOk()->assertJsonPath('data.plan', null);
        $this->postJson(self::STORE.'/cart/lines', ['product' => 'gold-membership', 'quantity' => 1])->assertUnprocessable()
            ->assertJsonValidationErrors(['product' => 'This subscription is not sold here now: ask the store about it.']);
        $this->withHeaders(['X-Cart-Token' => $token])->getJson(self::STORE.'/cart')->assertOk()
            ->assertJsonPath('data.lines.0.problem', 'unavailable')->assertJsonPath('data.lines.0.plan', null)->assertJsonPath('data.ready', false);

        // The form still names it - the one it sells, whatever it is now - with why it is not sold.
        $plans = $this->getJson(self::CATALOG.'/'.$this->items['Gold Membership']->id)->json('data.plans');
        $this->assertSame([['Gold', 'Gold is not active: only an active plan is sold online.']], array_map(fn (array $plan) => [$plan['name'], $plan['refusal']], $plans));

        // Active again, it sells - and with Subscriptions off, an order that bought it waits to be confirmed.
        $this->postJson(self::PLANS."/{$this->gold['id']}/status", ['status' => 'active'])->assertOk();
        $order = $this->placed(['gold-membership' => 1], '175.00');
        $this->postJson('/api/v1/apps/subscriptions/deactivate')->assertOk();

        $this->getJson(self::STORE.'/products/gold-membership')->assertOk()->assertJsonPath('data.plan', null);
        $this->getJson(self::ORDERS."/{$order->id}/confirmation")->assertOk()->assertJsonPath('data.ready', false)
            ->assertJsonPath('data.problems', ['Gold Membership is a subscription: turn on Subscriptions to confirm the order.']);
        $this->postJson(self::ORDERS."/{$order->id}/confirm")->assertStatus(409)
            ->assertJsonPath('message', 'Gold Membership is a subscription: turn on Subscriptions to confirm the order.');
        $this->assertSame(0, CustomerSubscription::count());
        $this->assertSame(EcommerceOrder::PENDING, $order->fresh()->status);
        $this->assertSame(1, EcommerceOrderLine::whereNotNull('plan_version')->count());
    }

    /** Doc 19 section 19.4: a store that sells in euros too still sells a plan in dollars alone, as it is billed in them. */
    public function test_a_plan_sells_in_its_own_currency_whichever_the_visitor_chose(): void
    {
        $this->sell('Gold Membership')->assertOk();
        $this->sell('Ceramic Mug', ['sales_method' => 'fixed_price', 'customer_plan_id' => null])->assertOk();
        $this->business->forceFill(['additional_currencies' => ['EUR']])->save();
        $this->store->update(['currencies' => ['USD', 'EUR']]);
        $this->business->exchangeRates()->create(['base_currency' => 'USD', 'currency' => 'EUR', 'rate' => '1.25', 'effective_date' => '2026-01-01']);
        $euros = $this->business->paymentAccounts()->create(['name' => 'Euro Bank', 'type' => 'bank', 'currency' => 'EUR']);
        $this->postJson('/api/v1/business-settings/ecommerce/payment-methods', ['name' => 'Euro Transfer', 'type' => 'bank_transfer', 'payment_account_id' => $euros->id, 'instructions' => 'Pay into the account.'])->assertCreated();

        // Seen in euros, it says its own price and currency, and is not bought until dollars are chosen.
        $this->withHeaders(['X-Store-Currency' => 'EUR'])->getJson(self::STORE.'/products/gold-membership')->assertOk()
            ->assertJsonPath('data.plan.price', '150.00')
            ->assertJsonPath('data.plan.currency', 'USD');
        $this->postJson(self::STORE.'/cart/lines', ['product' => 'gold-membership', 'quantity' => 1])->assertUnprocessable()
            ->assertJsonValidationErrors(['product' => 'This subscription is sold in USD: choose that currency first.']);

        // In a cart of dollars it is bought; the cart turned to euros keeps it, and waits.
        $token = $this->withHeaders(['X-Store-Currency' => 'USD'])->cartWith(['gold-membership' => 1, 'ceramic-mug' => 1]);
        $cart  = fn (string $currency) => $this->withHeaders(['X-Store-Currency' => $currency, 'X-Cart-Token' => $token])->getJson(self::STORE.'/cart')->assertOk();
        $cart('EUR')
            ->assertJsonPath('data.lines.0.problem', 'other_currency')
            ->assertJsonPath('data.lines.0.unit_price', null)
            ->assertJsonPath('data.lines.0.plan.currency', 'USD')
            ->assertJsonPath('data.lines.1.unit_price', '6.40')
            ->assertJsonPath('data.grand_total', '6.40')
            ->assertJsonPath('data.ready', false);
        $cart('USD')->assertJsonPath('data.lines.0.problem', null)->assertJsonPath('data.grand_total', '183.00')->assertJsonPath('data.ready', true);

        // Once the store no longer sells in its currency, it is not sold.
        $this->store->update(['currency' => 'EUR', 'currencies' => ['EUR']]);
        $cart('EUR')->assertJsonPath('data.lines.0.problem', 'unavailable')->assertJsonPath('data.lines.0.plan', null);
        $this->getJson(self::STORE.'/products/gold-membership')->assertJsonPath('data.plan', null);
    }
}
