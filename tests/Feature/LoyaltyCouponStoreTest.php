<?php

namespace Tests\Feature;

use App\Mail\StoreOrderMail;
use App\Models\Billing\Package;
use App\Models\Frontend\AppDependency;
use App\Models\Frontend\Application;
use App\Models\User\EcommerceOrder;
use App\Models\User\EcommerceOrderPromotion;
use App\Models\User\LoyaltyCouponRedemption;
use App\Models\User\SalesDocument;
use App\Models\User\StorefrontCustomer;
use App\Services\Documents\DocumentFormat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ChecksOutAStore;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\RunsAStorefront;
use Tests\Concerns\SignsInStoreCustomers;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase G2e: loyalty coupons at the online store's checkout (section
 * 21.26) - given in its discount code's field, checked by the backend at each
 * quote and again, locked, as the order is placed; taken beside the store's
 * discounts by their stacking rule; its use counted from the order's placing,
 * linked to the order's invoice as it is confirmed, and given back as the
 * order is cancelled. Its refusals said to the shopper, a guest or signed in.
 */
class LoyaltyCouponStoreTest extends TestCase
{
    use ChecksOutAStore;
    use OffersSalesLite;
    use RefreshDatabase;
    use RunsAStorefront;
    use SignsInStoreCustomers;
    use SignsIntoBusinesses;

    private const COUPONS = '/api/v1/loyalty/coupons';

    private const DISCOUNTS = '/api/v1/ecommerce/discounts';

    private const ORDERS = '/api/v1/ecommerce/orders';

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
    }

    public function test_a_coupon_given_as_the_code_takes_off_and_its_order_keeps_its_use(): void
    {
        $coupon = $this->coupon();

        $this->quoted(' store-10 ')
            ->assertJsonPath('data.discount', ['code' => 'STORE-10', 'name' => 'Store Ten', 'problem' => null])
            ->assertJsonPath('data.discounts', [['name' => 'Store Ten', 'code' => 'STORE-10', 'off' => '1.90']])
            ->assertJsonPath('data.totals.discount', '1.90')
            ->assertJsonPath('data.totals.grand_total', '22.10');
        $this->assertSame(0, LoyaltyCouponRedemption::count());

        $key = $this->place($this->freshCart(), $this->order('22.10', ['discount_code' => 'store-10']))->assertCreated()
            ->assertJsonPath('data.discounts', [['name' => 'Store Ten', 'code' => 'STORE-10', 'off' => '1.90']])
            ->json('data.key');
        $order = EcommerceOrder::sole();
        $this->assertSame(['22.10', '1.90', 'Coupon STORE-10 (Store Ten)'], [(string) $order->grand_total, (string) $order->discount_total, $order->discount_reason]);
        // A use from the order's placing - kept as the coupon's, not among the store's discounts.
        $this->assertSame(0, EcommerceOrderPromotion::count());
        $redemption = LoyaltyCouponRedemption::sole();
        $this->assertSame(
            [$coupon, 'STORE-10', 'store', $order->id, null, $order->contact_id, '1.90', 'USD', '1.90', true, null],
            [$redemption->coupon_id, $redemption->code, $redemption->channel, $redemption->ecommerce_order_id, $redemption->sales_document_id, $redemption->contact_id, (string) $redemption->amount, $redemption->currency, (string) $redemption->base_amount, $redemption->redeemed_at !== null, $redemption->released_at]
        );
        // Its e-mail names the coupon, as its page does.
        Mail::assertSent(StoreOrderMail::class, fn (StoreOrderMail $mail) => ($mail->order['totals']['Store Ten (STORE-10)'] ?? null) === '−'.$this->money('1.90'));
        $this->getJson(self::STORE."/orders/{$key}")->assertOk()->assertJsonPath('data.discounts', [['name' => 'Store Ten', 'code' => 'STORE-10', 'off' => '1.90']]);

        Sanctum::actingAs($this->user);
        $this->getJson(self::ORDERS."/{$order->id}/activity")->assertJsonPath('data.0.description', 'Online order EC-00001 placed on Rahman Shop by Karim Rahman, with coupon STORE-10');
        $this->getJson(self::COUPONS."/{$coupon}")->assertOk()->assertJsonPath('data.uses', 1);
        $this->getJson(self::COUPONS."/{$coupon}/redemptions")->assertOk()
            ->assertJsonPath('data.0.channel', 'store')
            ->assertJsonPath('data.0.order', ['id' => $order->id, 'number' => 'EC-00001'])
            ->assertJsonPath('data.0.sale', null)
            ->assertJsonPath('data.0.customer', 'Karim Rahman');

        // Confirmed: its invoice keeps the coupon's part of its discount, and the use is linked to it.
        $this->postJson(self::ORDERS."/{$order->id}/confirm")->assertOk()->assertJsonPath('data.invoice.balance_due', '22.10');
        $invoice = SalesDocument::sole();
        $this->assertSame(['1.90', '1.90', '22.10'], [(string) $invoice->coupon_discount, (string) $invoice->discount_total, (string) $invoice->grand_total]);
        $this->assertSame($invoice->id, $redemption->fresh()->sales_document_id);
        $this->getJson("/api/v1/sales/invoices/{$invoice->id}")->assertOk()->assertJsonPath('data.coupon', ['code' => 'STORE-10', 'amount' => '1.90']);
        $this->getJson(self::COUPONS."/{$coupon}/redemptions")->assertJsonPath('data.0.sale', ['id' => $invoice->id, 'number' => $invoice->number])
            ->assertJsonPath('data.0.order.number', 'EC-00001');

        // The business lowering the order's discount: the invoice's coupon part within it, the use kept - as a code's.
        $this->putJson(self::ORDERS."/{$order->id}/discount", ['type' => 'amount', 'value' => 1, 'reason' => 'A late delivery'])->assertOk();
        $this->assertSame(['1.00', '1.00'], [(string) $invoice->fresh()->coupon_discount, (string) $invoice->fresh()->discount_total]);
        $this->getJson(self::COUPONS."/{$coupon}")->assertJsonPath('data.uses', 1);
        $this->getJson(self::STORE."/orders/{$key}")->assertJsonPath('data.discounts', [])->assertJsonPath('data.totals.discount', '1.00');
    }

    public function test_a_coupon_goes_with_the_stores_discounts_by_the_stacking_rule(): void
    {
        $this->storeDiscount(['name' => 'Welcome', 'kind' => 'amount', 'value' => 2, 'combines' => true]);
        $this->coupon(['name' => 'Together', 'code' => 'TOGETHER', 'combines' => true]);
        $this->coupon(['name' => 'Alone', 'code' => 'ALONE', 'discount_type' => 'amount', 'discount_value' => 5]);
        $this->coupon(['name' => 'Small', 'code' => 'SMALL', 'discount_type' => 'amount', 'discount_value' => 1]);
        $this->coupon(['name' => 'Ship Free', 'code' => 'SHIP-FREE', 'discount_type' => 'free_shipping', 'discount_value' => null, 'combines' => true]);

        // Both go with others: each takes its own share of the prices - the larger first.
        $this->quoted('TOGETHER')
            ->assertJsonPath('data.discount.problem', null)
            ->assertJsonPath('data.discounts', [['name' => 'Welcome', 'code' => null, 'off' => '2.00'], ['name' => 'Together', 'code' => 'TOGETHER', 'off' => '1.90']])
            ->assertJsonPath('data.totals.grand_total', '20.10');
        // A coupon going with none, taking off more, comes first: the automatic one is left out without a word.
        $this->quoted('ALONE')
            ->assertJsonPath('data.discount.problem', null)
            ->assertJsonPath('data.discounts', [['name' => 'Alone', 'code' => 'ALONE', 'off' => '5.00']])
            ->assertJsonPath('data.totals.grand_total', '19.00');
        // Taking off less, it is the one left out - saying why.
        $this->quoted('SMALL')
            ->assertJsonPath('data.discount', ['code' => 'SMALL', 'name' => null, 'problem' => 'This code does not go with Welcome, already on your order.'])
            ->assertJsonPath('data.discounts', [['name' => 'Welcome', 'code' => null, 'off' => '2.00']])
            ->assertJsonPath('data.totals.grand_total', '22.00');
        // Free shipping takes the shipping's price, at the Online Store alone.
        $this->quoted('SHIP-FREE')
            ->assertJsonPath('data.discounts', [['name' => 'Ship Free', 'code' => 'SHIP-FREE', 'off' => '5.00'], ['name' => 'Welcome', 'code' => null, 'off' => '2.00']])
            ->assertJsonPath('data.totals.grand_total', '17.00');

        // Collected, there is no shipping to take off: the order keeps no coupon, and no use is counted.
        $pickup = ['delivery' => 'pickup', 'shipping_method_id' => null, 'pickup_point_id' => $this->ids['Dhaka'], 'payment_method_id' => $this->ids['Pay at the Shop'], 'discount_code' => 'SHIP-FREE'];
        $this->place($this->freshCart(['ceramic-mug' => 1]), $this->order('6.00', $pickup))->assertCreated()
            ->assertJsonPath('data.discounts', [['name' => 'Welcome', 'code' => null, 'off' => '2.00']]);
        $this->assertSame([0, 1], [LoyaltyCouponRedemption::count(), EcommerceOrderPromotion::count()]);

        // Placed together, the store's discount is kept as its own, the coupon as its use.
        $this->place($this->freshCart(), $this->order('20.10', ['discount_code' => 'TOGETHER']))->assertCreated()
            ->assertJsonPath('data.discounts', [['name' => 'Welcome', 'code' => null, 'off' => '2.00'], ['name' => 'Together', 'code' => 'TOGETHER', 'off' => '1.90']]);
        $order = EcommerceOrder::latest('id')->first();
        $this->assertSame(['3.90', 'Welcome; Coupon TOGETHER (Together)'], [(string) $order->discount_total, $order->discount_reason]);
        $this->assertSame(['Welcome'], $order->promotions()->pluck('name')->all());
        $this->assertSame([$order->id, '1.90'], [LoyaltyCouponRedemption::sole()->ecommerce_order_id, (string) LoyaltyCouponRedemption::sole()->amount]);
    }

    public function test_a_coupon_is_refused_at_the_store_saying_why(): void
    {
        $this->coupon(['name' => 'Sales Only', 'code' => 'SALES-ONLY', 'channels' => ['sales']]);
        $this->coupon(['name' => 'Drafted', 'code' => 'DRAFTED', 'status' => 'draft']);
        $this->coupon(['name' => 'Big Orders', 'code' => 'BIG-ORDERS', 'minimum' => 50]);
        $teapot = $this->business->items()->create(['type' => 'physical', 'usage' => 'both', 'name' => 'Teapot', 'unit' => 'Piece', 'sale_price' => '20.00']);
        $this->coupon(['name' => 'Teapots', 'code' => 'TEAPOTS', 'all_items' => false, 'items' => [['item_id' => $teapot->id]]]);
        $regulars = DB::table('customer_groups')->insertGetId(['workspace_id' => $this->business->id, 'name' => 'Regulars', 'created_at' => now(), 'updated_at' => now()]);
        $this->coupon(['name' => 'Regulars', 'code' => 'REGULARS', 'all_customers' => false, 'group_ids' => [$regulars]]);

        $problem = fn (string $code, ?string $customer = null) => $this->quoted($code, $customer)->json('data.discount.problem');

        $this->assertSame('This coupon is not taken at the Online Store.', $problem('SALES-ONLY'));
        // Not active, it is no valid code - as no code at all.
        $this->assertSame('This discount code is not valid.', $problem('DRAFTED'));
        $this->assertSame('This discount code is not valid.', $problem('NO-SUCH-CODE'));
        $this->assertSame('This coupon is for orders of '.$this->money('50.00').' or more.', $problem('BIG-ORDERS'));
        $this->assertSame('This coupon is for products not in your cart.', $problem('TEAPOTS'));
        $this->assertSame('Sign in to your account to use this coupon.', $problem('REGULARS'));

        // A guest placing it is refused under its field, nothing made.
        $this->place($this->freshCart(), $this->order('24.00', ['discount_code' => 'REGULARS']))
            ->assertUnprocessable()->assertJsonPath('errors.discount_code.0', 'Sign in to your account to use this coupon.');
        $this->assertSame([0, 0], [EcommerceOrder::count(), LoyaltyCouponRedemption::count()]);

        // Signed in, its customer is the account's contact, its e-mail verified.
        $karim = $this->verifiedCustomer();
        $this->assertSame('This coupon is not for your account.', $problem('REGULARS', $karim));
        DB::table('customer_group_contacts')->insert(['customer_group_id' => $regulars, 'contact_id' => StorefrontCustomer::where('email', 'karim@example.test')->value('contact_id'), 'added_by' => $this->user->id, 'added_at' => now()]);
        $this->quoted('REGULARS', $karim)->assertJsonPath('data.discount.problem', null)->assertJsonPath('data.totals.grand_total', '22.10');

        // An account signed in before its e-mail is verified, where the store allows it, has no customer yet.
        Sanctum::actingAs($this->user);
        $this->putJson('/api/v1/business-settings/ecommerce', ['guest_checkout' => true, 'verify_customer_email' => false, 'price_display' => 'without_tax', 'order_prefix' => 'EC-'])->assertOk();
        $rafi = $this->signUpCustomer('rafi@example.test', 'Rafi Ahmed')->json('data.token');
        $this->assertSame("Verify your account's e-mail to use this coupon.", $problem('REGULARS', $rafi));

        // The Loyalty app off, a coupon's code is no code.
        $this->asCustomer(null);
        Sanctum::actingAs($this->user);
        $this->postJson('/api/v1/apps/loyalty/deactivate')->assertOk();
        $this->assertSame('This discount code is not valid.', $problem('REGULARS', $karim));
    }

    public function test_its_uses_are_counted_as_orders_are_placed_and_a_cancelled_order_gives_its_use_back(): void
    {
        $last = $this->coupon(['name' => 'Last One', 'code' => 'LAST-ONE', 'usage_limit' => 1]);

        $this->place($this->freshCart(), $this->order('22.10', ['discount_code' => 'LAST-ONE']))->assertCreated();
        $first = EcommerceOrder::sole();
        $this->assertSame('This coupon has been used as many times as it may be.', $this->quoted('LAST-ONE')->json('data.discount.problem'));
        $this->place($this->freshCart(), $this->order('22.10', ['discount_code' => 'LAST-ONE']))
            ->assertUnprocessable()->assertJsonPath('errors.discount_code.0', 'This coupon has been used as many times as it may be.');
        $this->assertSame([1, 1], [EcommerceOrder::count(), LoyaltyCouponRedemption::count()]);

        // Cancelled before it is confirmed, its order gives the use back.
        Sanctum::actingAs($this->user);
        $this->postJson(self::ORDERS."/{$first->id}/cancel", ['reason' => 'Asked to.'])->assertOk();
        $this->assertNotNull(LoyaltyCouponRedemption::sole()->released_at);
        $this->getJson(self::COUPONS."/{$last}")->assertJsonPath('data.uses', 0);

        // Placed again, confirmed and cancelled: its invoice voided, the use given back again.
        $this->place($this->freshCart(), $this->order('22.10', ['discount_code' => 'LAST-ONE']))->assertCreated();
        $second = EcommerceOrder::latest('id')->first();
        Sanctum::actingAs($this->user);
        $this->postJson(self::ORDERS."/{$second->id}/confirm")->assertOk();
        $this->getJson(self::COUPONS."/{$last}")->assertJsonPath('data.uses', 1);
        $this->postJson(self::ORDERS."/{$second->id}/cancel", ['reason' => 'Out of stock.'])->assertOk();
        $redemption = LoyaltyCouponRedemption::where('ecommerce_order_id', $second->id)->sole();
        $this->assertSame([true, 'void'], [$redemption->released_at !== null, $second->fresh()->invoice->status->value]);
        $this->getJson(self::COUPONS."/{$last}")->assertJsonPath('data.uses', 0);
        $this->assertNull($this->quoted('LAST-ONE')->json('data.discount.problem'));
    }

    public function test_a_coupon_takes_nothing_off_a_gift_card(): void
    {
        // Doc 21 Phase H2j: what a gift card is sold for is what it is worth.
        $this->items['Gift Card'] = $this->business->items()->create(['type' => 'gift_card', 'unit' => 'Card', 'usage' => 'sales', 'name' => 'Gift Card', 'sale_price' => '25.00']);
        $this->listed('Gift Card');
        $this->coupon();
        $quoted = fn (array $products) => $this->quote($this->freshCart($products), [
            'address' => ['country' => 'BD'], 'billing_country' => 'BD', 'delivery' => 'shipping', 'shipping_method_id' => $this->ids['Standard'],
            'payment_method_id' => $this->ids['Bank Transfer'], 'discount_code' => 'store-10', 'email' => 'karim@example.test',
        ])->assertOk();

        // With the mugs and the towel, 10% of their 19.00 alone; with gift cards alone, refused, saying why.
        $quoted(['ceramic-mug' => 2, 'tea-towel' => 1, 'gift-card' => 1])
            ->assertJsonPath('data.discount.problem', null)
            ->assertJsonPath('data.totals.discount', '1.90')
            ->assertJsonPath('data.totals.grand_total', '47.10');
        $quoted(['gift-card' => 2])->assertJsonPath('data.discount.problem', 'A coupon takes nothing off gift cards.');
    }

    public function test_a_coupon_counting_each_customers_uses_is_for_those_signed_in(): void
    {
        $this->coupon(['name' => 'Once Each', 'code' => 'ONCE-EACH', 'discount_type' => 'amount', 'discount_value' => 3, 'per_customer_limit' => 1]);

        $this->assertSame('Sign in to your account to use this coupon.', $this->quoted('ONCE-EACH')->json('data.discount.problem'));

        $karim = $this->verifiedCustomer();
        $this->quoted('ONCE-EACH', $karim)->assertJsonPath('data.discount.problem', null)->assertJsonPath('data.totals.grand_total', '21.00');
        $this->asCustomer($karim);
        $this->place($this->cartWith(['ceramic-mug' => 2, 'tea-towel' => 1]), $this->order('21.00', ['discount_code' => 'ONCE-EACH']))->assertCreated();
        $contact = StorefrontCustomer::where('email', 'karim@example.test')->value('contact_id');
        $this->assertSame($contact, LoyaltyCouponRedemption::sole()->contact_id);

        // Theirs used, they are told so; another customer may still take it.
        $this->assertSame('You have used this coupon as many times as one may.', $this->quoted('ONCE-EACH', $karim)->json('data.discount.problem'));
        $nadia = $this->verifiedCustomer('nadia@example.test', 'Nadia Islam');
        $this->assertNull($this->quoted('ONCE-EACH', $nadia)->json('data.discount.problem'));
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

    /** An automatic discount of the store's, of $fields, on the whole order - made by the business. */
    private function storeDiscount(array $fields): void
    {
        Sanctum::actingAs($this->user);
        $this->postJson(self::DISCOUNTS, ['applies_to' => 'order', 'automatic' => true, ...$fields])->assertCreated();
    }

    /** Two mugs ($16) and a towel ($3), shipped by Standard ($5), quoted with $code - signed in by $customer's token, or a guest. */
    private function quoted(?string $code, ?string $customer = null)
    {
        $this->asCustomer($customer);

        return $this->quote($this->cartWith(['ceramic-mug' => 2, 'tea-towel' => 1]), [
            'address' => ['country' => 'BD'], 'billing_country' => 'BD', 'delivery' => 'shipping', 'shipping_method_id' => $this->ids['Standard'],
            'payment_method_id' => $this->ids['Bank Transfer'], 'discount_code' => $code, 'email' => 'karim@example.test',
        ])->assertOk();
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
