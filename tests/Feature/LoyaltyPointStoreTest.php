<?php

namespace Tests\Feature;

use App\Mail\StoreOrderMail;
use App\Models\Billing\Package;
use App\Models\Frontend\AppDependency;
use App\Models\Frontend\Application;
use App\Models\User\EcommerceOrder;
use App\Models\User\SalesDocument;
use App\Models\User\StorefrontCustomer;
use App\Services\Documents\DocumentFormat;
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
 * Doc 21 Phase G3e: loyalty points redeemed at the online store's checkout
 * (section 21.24) - the member signed in, priced at each quote after the
 * order's discounts and coupon, checked again with their member locked and
 * spent as the order is placed; linked to its invoice as it is confirmed;
 * given back as it is cancelled, confirmed or not. Its refusals said to the
 * shopper, a guest or signed in.
 *
 * Karim Rahman's contact is a member of Rewards Club: Stars, one per 10
 * spent, 100 redeemed for 5.00, 50 at least, half an order at most - with
 * 1,000. Two mugs ($16) and a towel ($3), shipped by Standard ($5): $24.
 */
class LoyaltyPointStoreTest extends TestCase
{
    use ChecksOutAStore;
    use OffersSalesLite;
    use RefreshDatabase;
    use RunsAStorefront;
    use SignsInStoreCustomers;
    use SignsIntoBusinesses;

    private const COUPONS = '/api/v1/loyalty/coupons';

    private const MEMBERS = '/api/v1/loyalty/members';

    private const ORDERS = '/api/v1/ecommerce/orders';

    private const CART = ['ceramic-mug' => 2, 'tea-towel' => 1];

    private string $karim;

    private int $member;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->travelTo('2026-11-27 10:00:00');
        $this->openStorefront(['Ceramic Mug' => ['sale_price' => '8.00'], 'Tea Towel' => ['sale_price' => '3.00']]);
        $this->listed('Ceramic Mug');
        $this->listed('Tea Towel');
        $this->setUpCheckout();

        $loyalty = Application::create(['app_key' => 'loyalty', 'name' => 'Loyalty', 'family_key' => 'loyalty', 'edition' => 'full', 'category_id' => Application::where('app_key', 'ecommerce')->value('category_id'), 'sort_order' => 70, 'is_active' => true, 'status' => 'available']);
        $loyalty->packages()->attach(Package::pluck('id'));
        AppDependency::create(['app_id' => $loyalty->id, 'requires_family' => 'sales', 'min_edition' => 'lite']);
        $this->postJson('/api/v1/apps/loyalty/activate')->assertOk();

        // Karim Rahman, a verified account - its contact a member of Rewards Club, with 1,000 Stars.
        $this->karim = $this->verifiedCustomer();
        Sanctum::actingAs($this->user);
        $programme = $this->postJson('/api/v1/loyalty/programmes', [
            'name' => 'Rewards Club', 'points_name' => 'Stars', 'earn_points' => 1, 'earn_per' => 10, 'starts_on' => '2026-11-01', 'channels' => ['store'],
            'redeem_points' => 100, 'redeem_value' => '5.00', 'redeem_minimum' => 50, 'redeem_max_percent' => 50,
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/loyalty/programmes/{$programme}/activate")->assertOk();
        $contact      = StorefrontCustomer::where('email', 'karim@example.test')->value('contact_id');
        $this->member = $this->postJson(self::MEMBERS, ['programme_id' => $programme, 'contact_id' => $contact])->assertCreated()->json('data.id');
        $this->postJson(self::MEMBERS."/{$this->member}/adjust", ['points' => 1000, 'reason' => 'Welcome gift'])->assertSuccessful();
    }

    public function test_a_members_points_are_priced_at_checkout_and_spent_as_the_order_is_placed(): void
    {
        // 200 Stars take 10.00 off the 24.00, before tax.
        $this->quoted(200, $this->karim)
            ->assertJsonPath('data.points', ['points' => 200, 'off' => '10.00'])
            ->assertJsonPath('data.points_refused', null)
            ->assertJsonPath('data.points_available', ['available' => 1000, 'name' => 'Stars'])
            ->assertJsonPath('data.discounts', [])
            ->assertJsonPath('data.totals.discount', '10.00')
            ->assertJsonPath('data.totals.grand_total', '14.00');
        // Signed in, the member's Stars are said with none given; a guest has none.
        $this->quoted(null, $this->karim)->assertJsonPath('data.points', null)->assertJsonPath('data.points_available.available', 1000);
        $this->quoted(null, null)->assertJsonPath('data.points_available', null)->assertJsonPath('data.totals.grand_total', '24.00');

        $this->asCustomer($this->karim);
        $key = $this->place($this->cartWith(self::CART), $this->order('14.00', ['loyalty_points' => 200]))->assertCreated()
            ->assertJsonPath('data.discounts', [['name' => 'Loyalty Points (200)', 'code' => null, 'off' => '10.00']])
            ->json('data.key');
        $order = EcommerceOrder::sole();
        $this->assertSame(
            [200, '10.00', '10.00', '14.00', 'Loyalty Points (200)'],
            [$order->points_redeemed, (string) $order->points_discount, (string) $order->discount_total, (string) $order->grand_total, $order->discount_reason],
        );
        // Its e-mail names them, as its page does.
        Mail::assertSent(StoreOrderMail::class, fn (StoreOrderMail $mail) => ($mail->order['totals']['Loyalty Points (200)'] ?? null) === '−'.$this->money('10.00'));
        $this->asCustomer(null)->getJson(self::STORE."/orders/{$key}")->assertOk()->assertJsonPath('data.discounts', [['name' => 'Loyalty Points (200)', 'code' => null, 'off' => '10.00']]);

        // Spent as it was placed: the member's Redeemed entry opens the order.
        $this->assertSame(800, $this->available());
        $spent = $this->entries()[0];
        $this->assertSame(
            ['redeemed', -200, 'Redeemed on order EC-00001', ['id' => $order->id, 'number' => 'EC-00001'], null, null, 'storefront'],
            [$spent['type'], $spent['points'], $spent['reason'], $spent['order'], $spent['sale'], $spent['by'], $spent['source']],
        );
        $this->getJson(self::ORDERS."/{$order->id}/activity")->assertJsonPath('data.0.description', 'Online order EC-00001 placed on Rahman Shop by Karim Rahman, with 200 loyalty points');

        // Confirmed: its invoice keeps them and their part of its discount, and the entry is the invoice's too.
        $this->postJson(self::ORDERS."/{$order->id}/confirm")->assertOk()->assertJsonPath('data.invoice.balance_due', '14.00');
        $invoice = SalesDocument::sole();
        $this->assertSame([200, '10.00', '10.00', '14.00'], [$invoice->points_redeemed, (string) $invoice->points_discount, (string) $invoice->discount_total, (string) $invoice->grand_total]);
        $this->getJson("/api/v1/sales/invoices/{$invoice->id}")->assertOk()->assertJsonPath('data.points', ['points' => 200, 'amount' => '10.00']);
        $spent = collect($this->entries())->firstWhere('reason', 'Redeemed on order EC-00001');
        $this->assertSame([['id' => $invoice->id, 'type' => 'invoice', 'number' => $invoice->number], 'EC-00001'], [$spent['sale'], $spent['order']['number']]);

        // The business lowering the order's discount: the invoice's points part within it - the points stay spent.
        $this->putJson(self::ORDERS."/{$order->id}/discount", ['type' => 'amount', 'value' => 6, 'reason' => 'Corrected'])->assertOk();
        $this->assertSame([200, '6.00', '6.00'], [$invoice->fresh()->points_redeemed, (string) $invoice->fresh()->points_discount, (string) $invoice->fresh()->discount_total]);
        $this->assertSame(800, $this->available());
        $this->asCustomer(null)->getJson(self::STORE."/orders/{$key}")->assertJsonPath('data.discounts', [])->assertJsonPath('data.totals.discount', '6.00');
    }

    public function test_points_go_after_the_coupon_and_are_refused_saying_why(): void
    {
        $this->coupon();

        // The coupon's 1.90 off first; then 200 Stars on the 22.10 left - half of it at most, 11.05.
        $this->quoted(200, $this->karim, 'store-10')
            ->assertJsonPath('data.discounts', [['name' => 'Store Ten', 'code' => 'STORE-10', 'off' => '1.90']])
            ->assertJsonPath('data.points', ['points' => 200, 'off' => '10.00'])
            ->assertJsonPath('data.totals.discount', '11.90')
            ->assertJsonPath('data.totals.grand_total', '12.10');

        $refused = fn (?int $points, ?string $customer) => $this->quoted($points, $customer)->json('data.points_refused');

        $this->assertSame('At least 50 Stars are redeemed at once.', $refused(20, $this->karim));
        $this->assertSame('You have 1,000 Stars available.', $refused(2000, $this->karim));
        // Half of the 24.00 at most: 12.00, 240 Stars.
        $this->assertSame('Stars pay at most 50% of an order - 240 Stars on this one.', $refused(300, $this->karim));
        $this->assertSame('Sign in to your account to redeem your points.', $refused(100, null));

        // Placed by a guest, or for more than they have: refused under the field, nothing made.
        $this->place($this->freshCart(), $this->order('24.00', ['loyalty_points' => 100]))
            ->assertUnprocessable()->assertJsonPath('errors.loyalty_points.0', 'Sign in to your account to redeem your points.');
        $this->asCustomer($this->karim);
        $this->place($this->cartWith(self::CART), $this->order('24.00', ['loyalty_points' => 2000]))
            ->assertUnprocessable()->assertJsonPath('errors.loyalty_points.0', 'You have 1,000 Stars available.');
        $this->assertSame(0, EcommerceOrder::count());
        $this->assertSame(1000, $this->available());

        // An account whose customer is no member; one signed in before its e-mail is verified, where the store allows it.
        $nadia = $this->verifiedCustomer('nadia@example.test', 'Nadia Islam');
        $this->assertSame('Your account has no points to redeem at this store.', $refused(100, $nadia));
        $this->quoted(null, $nadia)->assertJsonPath('data.points_available', null);
        $this->asCustomer(null);
        Sanctum::actingAs($this->user);
        $this->putJson('/api/v1/business-settings/ecommerce', ['guest_checkout' => true, 'verify_customer_email' => false, 'price_display' => 'without_tax', 'order_prefix' => 'EC-'])->assertOk();
        $rafi = $this->signUpCustomer('rafi@example.test', 'Rafi Ahmed')->json('data.token');
        $this->assertSame("Verify your account's e-mail to redeem your points.", $refused(100, $rafi));

        // The Loyalty app off: no points are redeemed at all.
        $this->asCustomer(null);
        Sanctum::actingAs($this->user);
        $this->postJson('/api/v1/apps/loyalty/deactivate')->assertOk();
        $this->assertSame('Points are not redeemed at this store.', $refused(100, $this->karim));
        $this->quoted(null, $this->karim)->assertJsonPath('data.points_available', null);
    }

    public function test_points_do_not_pay_for_gift_cards(): void
    {
        // Doc 21 Phase H2j: what a gift card is sold for is what it is worth.
        $this->items['Gift Card'] = $this->business->items()->create(['type' => 'gift_card', 'unit' => 'Card', 'usage' => 'sales', 'name' => 'Gift Card', 'sale_price' => '25.00']);
        $this->listed('Gift Card');
        $quoted = function (array $products, int $points) {
            $this->asCustomer($this->karim);

            return $this->quote($this->cartWith($products), [
                'address' => ['country' => 'BD'], 'billing_country' => 'BD', 'delivery' => 'shipping', 'shipping_method_id' => $this->ids['Standard'],
                'payment_method_id' => $this->ids['Bank Transfer'], 'loyalty_points' => $points, 'email' => 'karim@example.test',
            ])->assertOk();
        };
        $withCard = ['ceramic-mug' => 2, 'tea-towel' => 1, 'gift-card' => 1];

        // With the mugs and the towel, half of their 24.00 with its shipping at most - the card's 25.00 left out.
        $this->assertSame('Stars pay at most 50% of an order - 240 Stars on this one.', $quoted($withCard, 300)->json('data.points_refused'));
        $quoted($withCard, 240)->assertJsonPath('data.points', ['points' => 240, 'off' => '12.00'])->assertJsonPath('data.totals.grand_total', '37.00');
        // With gift cards alone, refused, saying why.
        $this->assertSame('Stars do not pay for gift cards.', $quoted(['gift-card' => 2], 100)->json('data.points_refused'));
    }

    public function test_a_cancelled_order_gives_its_points_back_confirmed_or_not(): void
    {
        $this->asCustomer($this->karim);
        $this->place($this->cartWith(self::CART), $this->order('14.00', ['loyalty_points' => 200]))->assertCreated();
        $first = EcommerceOrder::sole();
        $this->assertSame(800, $this->available());

        // Cancelled before it is confirmed: all of them given back, its entry opening the order.
        $this->postJson(self::ORDERS."/{$first->id}/cancel", ['reason' => 'Asked to.'])->assertOk();
        $this->assertSame(1000, $this->available());
        $back = $this->entries()[0];
        $this->assertSame(['redeemed', 200, 'Given back: order EC-00001 cancelled', 'EC-00001'], [$back['type'], $back['points'], $back['reason'], $back['order']['number']]);

        // Placed again, confirmed and cancelled: its invoice voided gives them back - once.
        $this->asCustomer($this->karim);
        $this->place($this->cartWith(self::CART), $this->order('14.00', ['loyalty_points' => 200]))->assertCreated();
        $second = EcommerceOrder::latest('id')->first();
        $this->postJson(self::ORDERS."/{$second->id}/confirm")->assertOk();
        $this->assertSame(800, $this->available());
        $this->postJson(self::ORDERS."/{$second->id}/cancel", ['reason' => 'Out of stock.'])->assertOk();
        $invoice = $second->fresh()->invoice;
        $this->assertSame('void', $invoice->status->value);
        $this->assertSame(1000, $this->available());
        $given = collect($this->entries())->filter(fn (array $entry) => str_starts_with((string) $entry['reason'], 'Given back: '))->pluck('reason')->all();
        $this->assertSame(["Given back: invoice {$invoice->number} voided", 'Given back: order EC-00001 cancelled'], $given);
    }

    /** Karim's Stars available, as the business sees them. */
    private function available(): int
    {
        $this->asCustomer(null);
        Sanctum::actingAs($this->user);

        return $this->getJson(self::MEMBERS."/{$this->member}")->assertOk()->json('data.available_points');
    }

    /** Karim's entries, newest first, as the business sees them. */
    private function entries(): array
    {
        $this->asCustomer(null);
        Sanctum::actingAs($this->user);

        return $this->getJson(self::MEMBERS."/{$this->member}/entries")->assertOk()->json('data');
    }

    /** The cart quoted with $points - and a $code - signed in by $customer's token, or a guest. */
    private function quoted(?int $points, ?string $customer, ?string $code = null)
    {
        $this->asCustomer($customer);

        return $this->quote($this->cartWith(self::CART), [
            'address' => ['country' => 'BD'], 'billing_country' => 'BD', 'delivery' => 'shipping', 'shipping_method_id' => $this->ids['Standard'],
            'payment_method_id' => $this->ids['Bank Transfer'], 'discount_code' => $code, 'loyalty_points' => $points, 'email' => 'karim@example.test',
        ])->assertOk();
    }

    /** A coupon of $more over a 10% one at the Online Store, for everyone, on everything - its id, made by the business. */
    private function coupon(array $more = []): int
    {
        Sanctum::actingAs($this->user);

        return $this->postJson(self::COUPONS, [
            'name' => 'Store Ten', 'code' => 'STORE-10', 'discount_type' => 'percentage', 'discount_value' => 10, 'channels' => ['store'],
            'all_customers' => true, 'all_items' => true, 'status' => 'active', ...$more,
        ])->assertCreated()->json('data.id');
    }

    /** A guest's new cart of $products - two mugs and a towel unless said. */
    private function freshCart(array $products = ['ceramic-mug' => 2, 'tea-towel' => 1]): string
    {
        $this->asCustomer(null);

        return $this->cartWith($products);
    }

    private function money(string $amount): string
    {
        return (new DocumentFormat('d M Y', 'comma_dot'))->money($amount, 'USD');
    }
}
