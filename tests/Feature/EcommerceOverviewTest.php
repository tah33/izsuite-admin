<?php

namespace Tests\Feature;

use App\Models\User\EcommerceCart;
use App\Models\User\EcommerceOrder;
use App\Models\User\SalesDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\AsksForReturns;
use Tests\Concerns\ChecksOutAStore;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\RunsAStorefront;
use Tests\Concerns\SignsInStoreCustomers;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * The eCommerce Overview and the Dashboard's eCommerce card (Doc 19 sections
 * 19.3 and 19.40 - Phase J1): in a period, at the user's locations, in the
 * base currency - the orders placed (cancelled apart), the sales its issued
 * invoices make and the average order, the orders waiting now for payment and
 * delivery, carts abandoned and recovered, returns and refunds, and the top
 * products; under View Orders.
 */
class EcommerceOverviewTest extends TestCase
{
    use AsksForReturns;
    use ChecksOutAStore;
    use OffersSalesLite;
    use RefreshDatabase;
    use RunsAStorefront;
    use SignsInStoreCustomers;
    use SignsIntoBusinesses;

    private const OVERVIEW = '/api/v1/ecommerce/overview';

    protected function setUp(): void
    {
        parent::setUp();

        $this->openReturnsStore();
    }

    /** A mug ordered by a guest, not yet confirmed. */
    private function pending(): EcommerceOrder
    {
        $this->asCustomer(null);
        $cart = $this->cartWith(['ceramic-mug' => 1]);
        $this->withHeaders(['X-Cart-Token' => $cart])->postJson(self::STORE.'/checkout', $this->order('13.00', ['payment_method_id' => $this->ids['Cash on Delivery']]))->assertCreated();
        $this->flushHeaders();
        Sanctum::actingAs($this->user);

        return EcommerceOrder::query()->latest('id')->firstOrFail();
    }

    /**
     * EC-00001 confirmed, unpaid, its mugs shipped and one asked back;
     * EC-00002 confirmed, paid in full and a mug refunded by its method;
     * EC-00003 waiting to be confirmed; EC-00004 cancelled; a cart abandoned,
     * and one placed after its recovery e-mail.
     */
    private function trade(): void
    {
        $first = $this->placed();
        $this->ship($first);
        $this->asked($first);

        $second = $this->placed();
        Sanctum::actingAs($this->user);
        $this->postJson(self::ORDERS."/{$second->id}/payments", ['amount' => '28.00', 'payment_date' => self::TODAY])->assertOk();
        $mug = SalesDocument::query()->findOrFail($second->refresh()->sales_document_id)->lines->first()->id;
        $this->postJson(self::ORDERS."/{$second->id}/refunds", ['lines' => [['line' => $mug, 'quantity' => 1, 'unit_price' => '8.00']], 'reason' => 'Chipped.', 'back' => 'method'])->assertOk();

        $this->pending();
        $cancelled = $this->pending();
        $this->postJson(self::ORDERS."/{$cancelled->id}/cancel", ['reason' => 'The customer asked us to.'])->assertOk();

        $this->asCustomer(null);
        $this->cartWith(['tea-towel' => 1]);
        $this->asCustomer(null);
        $this->cartWith(['ceramic-mug' => 1]);
        $carts = EcommerceCart::query()->where('status', EcommerceCart::ACTIVE)->orderBy('id')->get();
        $carts[0]->forceFill(['status' => EcommerceCart::ABANDONED, 'abandoned_at' => now()])->save();
        $carts[1]->forceFill(['status' => EcommerceCart::CONVERTED, 'recovery_sent_at' => now(), 'converted_at' => now()])->save();
        $this->flushHeaders();
        Sanctum::actingAs($this->user);
    }

    public function test_the_overview_counts_the_period_at_the_users_locations(): void
    {
        $this->trade();

        $this->getJson(self::OVERVIEW)->assertOk()
            ->assertJsonMissingPath('data.range')
            ->assertJsonPath('data.from', '2026-11-01')
            ->assertJsonPath('data.to', '2026-11-30')
            ->assertJsonPath('data.currency', 'USD')
            ->assertJsonPath('data.orders', ['count' => 3, 'cancelled' => 1])
            ->assertJsonPath('data.sales', ['count' => 2, 'total' => '56.00', 'average' => '28.00'])
            ->assertJsonPath('data.awaiting_payment.count', 2)
            ->assertJsonPath('data.awaiting_payment.orders.0', [
                'id' => EcommerceOrder::query()->where('number', 'EC-00001')->value('id'), 'number' => 'EC-00001', 'customer' => 'Karim Rahman', 'currency' => 'USD', 'total' => '28.00',
                'status' => 'unpaid', 'placed_at' => '2026-11-29T10:00:00+00:00',
            ])
            ->assertJsonPath('data.awaiting_payment.orders.1.number', 'EC-00003')
            ->assertJsonPath('data.awaiting_fulfilment.count', 2)
            ->assertJsonPath('data.awaiting_fulfilment.orders.0.status', 'partially_fulfilled')
            ->assertJsonPath('data.awaiting_fulfilment.orders.1.number', 'EC-00002')
            ->assertJsonPath('data.carts', ['abandoned' => 1, 'recovered' => 1])
            ->assertJsonPath('data.returns', ['returns' => 1, 'refunds' => 1, 'credited' => '8.00', 'refunded' => '8.00'])
            ->assertJsonPath('data.top_products', [
                ['name' => 'Ceramic Mug', 'quantity' => '4.000', 'amount' => '32.00'],
                ['name' => 'E-Book', 'quantity' => '2.000', 'amount' => '8.00'],
                ['name' => 'Tea Towel', 'quantity' => '2.000', 'amount' => '6.00'],
            ]);

        // Another period: nothing in it - the orders waiting are as they stand now.
        $this->getJson(self::OVERVIEW.'?range=custom&date_from=2026-10-01&date_to=2026-10-31')->assertOk()
            ->assertJsonPath('data.from', '2026-10-01')
            ->assertJsonPath('data.orders', ['count' => 0, 'cancelled' => 0])
            ->assertJsonPath('data.sales', ['count' => 0, 'total' => '0.00', 'average' => '0.00'])
            ->assertJsonPath('data.carts', ['abandoned' => 0, 'recovered' => 0])
            ->assertJsonPath('data.top_products', [])
            ->assertJsonPath('data.awaiting_payment.count', 2);
        // The page sends a custom range's two days alone.
        $this->getJson(self::OVERVIEW.'?date_from=2026-10-01&date_to=2026-10-31')->assertOk()->assertJsonPath('data.to', '2026-10-31')->assertJsonPath('data.orders.count', 0);
        $this->getJson(self::OVERVIEW.'?range=yesterday')->assertUnprocessable()->assertJsonValidationErrors('range');
        $this->getJson(self::OVERVIEW.'?range=custom')->assertJsonValidationErrors(['date_from', 'date_to']);

        // Under View Orders, at the member's locations.
        Sanctum::actingAs($this->member(['ecommerce.store.view']));
        $this->getJson(self::OVERVIEW)->assertForbidden();
        $elsewhere = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Chattogram', 'code' => 'CTG']);
        Sanctum::actingAs($this->member(['ecommerce.orders.view'], [$elsewhere->id]));
        $this->getJson(self::OVERVIEW)->assertOk()
            ->assertJsonPath('data.orders.count', 0)
            ->assertJsonPath('data.sales.total', '0.00')
            ->assertJsonPath('data.awaiting_payment', ['count' => 0, 'orders' => []])
            ->assertJsonPath('data.carts', ['abandoned' => 0, 'recovered' => 0])
            ->assertJsonPath('data.returns.refunds', 0);
    }

    public function test_the_dashboard_shows_ecommerce_over_its_range_without_the_lists(): void
    {
        $this->trade();

        $this->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonPath('data.ecommerce.sales.total', '56.00')
            ->assertJsonPath('data.ecommerce.orders.count', 3)
            ->assertJsonPath('data.ecommerce.awaiting_payment', ['count' => 2])
            ->assertJsonPath('data.ecommerce.awaiting_fulfilment', ['count' => 2])
            ->assertJsonMissingPath('data.ecommerce.from')
            ->assertJsonCount(3, 'data.ecommerce.top_products');
        $this->getJson('/api/v1/dashboard?range=custom&date_from=2026-10-01&date_to=2026-10-31')->assertJsonPath('data.ecommerce.sales.total', '0.00');

        // A role that may not view orders has no card.
        Sanctum::actingAs($this->member(['dashboard.view', 'ecommerce.store.view']));
        $this->getJson('/api/v1/dashboard')->assertOk()->assertJsonPath('data.ecommerce', null);
    }
}
