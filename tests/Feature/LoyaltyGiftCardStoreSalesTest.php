<?php

namespace Tests\Feature;

use App\Mail\RecordMail;
use App\Mail\StoreOrderMail;
use App\Models\Billing\Package;
use App\Models\Frontend\AppDependency;
use App\Models\Frontend\Application;
use App\Models\User\EcommerceOrder;
use App\Models\User\EcommerceOrderEmail;
use App\Models\User\LoyaltyGiftCard;
use App\Models\User\PriceList;
use App\Models\User\SalesDocument;
use App\Models\User\Workspace;
use App\Repositories\User\TaxRateRepository;
use App\Services\Api\Ecommerce\StoreOrderMailer;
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
 * Doc 21 Phase H2j: gift cards sold at the online store - a gift card item
 * listed as any product is, never shipped, at its value with no tax and no
 * price list's price; given as its order's invoice is paid in full, their
 * codes e-mailed under the store's name, kept with the order's e-mails; the
 * order's pages listing them, never their codes. (The store's discounts,
 * coupons, points and gift cards taking nothing off them are in their own
 * tests: EcommerceDiscountCodesTest, LoyaltyCouponStoreTest,
 * LoyaltyPointStoreTest and LoyaltyGiftCardStoreTest.)
 */
class LoyaltyGiftCardStoreSalesTest extends TestCase
{
    use ChecksOutAStore;
    use OffersSalesLite;
    use RefreshDatabase;
    use RunsAStorefront;
    use SignsInStoreCustomers;
    use SignsIntoBusinesses;

    private const ORDERS = '/api/v1/ecommerce/orders';

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->travelTo('2026-12-19 10:00:00');
        $this->openStorefront([
            'Ceramic Mug' => ['sale_price' => '8.00'],
            'Gift Card'   => ['type' => 'gift_card', 'unit' => 'Card', 'sale_price' => '25.00'],
        ]);
        $this->listed('Ceramic Mug');
        $this->setUpCheckout();

        $loyalty = Application::create(['app_key' => 'loyalty', 'name' => 'Loyalty', 'family_key' => 'loyalty', 'edition' => 'full', 'category_id' => Application::where('app_key', 'ecommerce')->value('category_id'), 'sort_order' => 70, 'is_active' => true, 'status' => 'available']);
        $loyalty->packages()->attach(Package::pluck('id'));
        AppDependency::create(['app_id' => $loyalty->id, 'requires_family' => 'sales', 'min_edition' => 'lite']);
        $this->postJson('/api/v1/apps/loyalty/activate')->assertOk();
    }

    public function test_a_gift_card_is_sold_online_never_shipped_at_its_value_and_its_codes_e_mailed_under_the_stores_name(): void
    {
        // Taxes on, VAT the default; full Sales, the store selling at a price list taking 10% off everything.
        $vat = $this->business->taxRates()->create(['name' => 'VAT', 'code' => 'VAT10', 'rate' => '10', 'treatment' => 'standard', 'for_sales' => true, 'effective_from' => '2026-01-01']);
        app(TaxRateRepository::class)->setDefault($this->business, 'sales', $vat);
        $this->business->forceFill(['tax_mode' => Workspace::TAXES_ENABLED, 'price_tax_mode' => 'exclusive'])->save();
        $sales = Application::create(['app_key' => 'sales', 'name' => 'Sales', 'family_key' => 'sales', 'edition' => 'full', 'category_id' => Application::first()->category_id, 'sort_order' => 10, 'is_active' => true, 'status' => 'available']);
        $sales->packages()->attach(Package::pluck('id'));
        $this->postJson('/api/v1/apps/sales/activate')->assertOk();
        $list = PriceList::query()->forceCreate(['workspace_id' => $this->business->id, 'name' => 'Online Prices', 'currency' => 'USD', 'is_active' => true, 'all_customers' => true, 'all_locations' => true]);
        $list->rules()->create(['target' => 'all', 'min_quantity' => 1, 'method' => 'discount', 'value' => '10', 'position' => 1]);
        $this->putJson('/api/v1/ecommerce/storefronts/'.$this->store->id, [
            'name' => 'Rahman Shop', 'code' => 'rahman-shop', 'status' => 'live', 'default_language' => 'en', 'currency' => 'USD', 'countries' => ['BD'], 'location_id' => $this->store->location_id, 'price_list_id' => $list->id,
        ])->assertOk();

        // The gift card listed as any product is, its item offered for sale.
        $this->putJson('/api/v1/ecommerce/catalog/'.$this->items['Gift Card']->id, [
            'title' => 'Gift Card', 'status' => 'published', 'visibility' => 'public', 'sales_method' => 'fixed_price', 'availability' => 'available', 'all_storefronts' => true,
        ])->assertSuccessful();

        // On the store: the mug at the list's price, with its tax; the gift card at its value - no list, no tax.
        // Phase H2k: the product page says which is a gift card.
        $this->getJson(self::STORE.'/products/ceramic-mug')->assertOk()->assertJsonPath('data.price', '7.92')->assertJsonPath('data.gift_card', false);
        $this->getJson(self::STORE.'/products/gift-card')->assertOk()->assertJsonPath('data.price', '25.00')->assertJsonPath('data.gift_card', true);

        // Two bought by Karim, signed in: nothing to deliver, no tax, no shipping.
        $karim = $this->verifiedCustomer();
        $this->asCustomer($karim);
        $cart = $this->cartWith(['gift-card' => 2]);
        $this->quote($cart, ['address' => ['country' => 'BD'], 'billing_country' => 'BD', 'payment_method_id' => $this->ids['Bank Transfer']])->assertOk()
            ->assertJsonPath('data.needs_delivery', false)
            ->assertJsonPath('data.totals.grand_total', '50.00');
        // Phase H2k: its confirmation counting the cards still to come.
        $this->place($cart, $this->order('50.00', ['delivery' => null, 'shipping_method_id' => null]))->assertCreated()
            ->assertJsonPath('data.gift_cards_sold', [])
            ->assertJsonPath('data.gift_cards_owed', 2);
        $order = EcommerceOrder::sole();
        $line  = $order->lines->sole();
        $this->assertSame([false, '25.00', 'item', null], [(bool) $line->shipped, (string) $line->unit_price, $line->price_source, $line->tax_rate_id]);
        $this->assertSame([EcommerceOrder::NONE, '50.00', '0.00'], [$order->delivery, (string) $order->grand_total, (string) $order->tax_total]);

        // Confirmed, its invoice takes no tax; paid in part, no card yet.
        $this->admin()->postJson(self::ORDERS."/{$order->id}/confirm")->assertOk()->assertJsonPath('data.invoice.balance_due', '50.00');
        $invoice = SalesDocument::sole();
        $this->assertSame([null, '0.00'], [$invoice->lines->sole()->tax_rate_id, (string) $invoice->tax_total]);
        $this->postJson(self::ORDERS."/{$order->id}/payments", ['amount' => '20.00', 'payment_date' => '2026-12-19'])->assertOk();
        $this->assertSame(0, LoyaltyGiftCard::count());
        $this->asCustomer($karim)->getJson(self::STORE."/account/orders/{$order->id}")->assertOk()->assertJsonPath('data.gift_cards_sold', [])->assertJsonPath('data.gift_cards_owed', 2);
        $this->admin();
        Mail::assertNotSent(StoreOrderMail::class, fn (StoreOrderMail $mail) => $mail->order['kind'] === EcommerceOrderEmail::GIFT_CARDS_DELIVERED);

        // Paid in full: a card for each, the order completed - nothing to deliver by hand.
        $this->postJson(self::ORDERS."/{$order->id}/payments", ['amount' => '30.00', 'payment_date' => '2026-12-19'])->assertOk();
        $cards = LoyaltyGiftCard::orderBy('id')->get();
        $this->assertSame([['25.00', 'USD', 'active'], ['25.00', 'USD', 'active']], $cards->map(fn (LoyaltyGiftCard $card) => [(string) $card->initial_value, $card->currency, $card->status])->all());
        $this->assertSame(['paid', 'fulfilled', 'completed'], [$order->fresh()->payment_status, $order->fresh()->fulfilment_status, $order->fresh()->status]);

        // Their codes e-mailed under the store's name, as the order's other e-mails are - not the business's gift card e-mail.
        Mail::assertSent(StoreOrderMail::class, fn (StoreOrderMail $mail) => $mail->hasTo('karim@example.test')
            && $mail->order['kind'] === EcommerceOrderEmail::GIFT_CARDS_DELIVERED
            && $mail->mailSubject === 'Your gift cards from order EC-00001 at Rahman Shop are ready'
            && $mail->storeName === 'Rahman Shop'
            && $mail->order['delivery_title'] === 'Your gift cards'
            && $mail->order['delivery'] === "Gift card {$cards[0]->number}, worth {$this->money('25.00')}\nCode: ".LoyaltyGiftCard::written($cards[0]->code)
                ."\n\nGift card {$cards[1]->number}, worth {$this->money('25.00')}\nCode: ".LoyaltyGiftCard::written($cards[1]->code)
                ."\n\nGive a code when you pay with its card. Keep the codes safe: whoever has one can spend its card."
            && $mail->order['payment_shown'] === false
            && array_column($mail->order['lines'], 'title') === ['Gift Card']
            && str_contains($mail->render(), 'Your gift cards from your order <strong>EC-00001</strong> are ready to use:'));
        Mail::assertNotSent(RecordMail::class, fn (RecordMail $mail) => str_contains($mail->mailSubject, 'gift card'));
        $this->assertSame(['sent', 'karim@example.test'], [EcommerceOrderEmail::where('kind', EcommerceOrderEmail::GIFT_CARDS_DELIVERED)->sole()->status, EcommerceOrderEmail::where('kind', EcommerceOrderEmail::GIFT_CARDS_DELIVERED)->sole()->to]);

        // The order's pages list them - never their codes: the business's with where each stands, Karim's with its value.
        $sold = fn (LoyaltyGiftCard $card, string $status) => ['id' => $card->id, 'number' => $card->number, 'last4' => $card->last4, 'value' => '25.00', 'balance' => '25.00', 'status' => $status];
        $this->admin()->getJson(self::ORDERS."/{$order->id}")->assertOk()
            ->assertJsonPath('data.gift_cards_sold', [$sold($cards[0], 'active'), $sold($cards[1], 'active')])
            ->assertJsonPath('data.deliverables', []);
        $mine = fn (LoyaltyGiftCard $card, bool $back) => ['number' => $card->number, 'last4' => $card->last4, 'value' => '25.00', 'taken_back' => $back];
        $this->asCustomer($karim)->getJson(self::STORE."/account/orders/{$order->id}")->assertOk()
            ->assertJsonPath('data.gift_cards_sold', [$mine($cards[0], false), $mine($cards[1], false)])
            ->assertJsonPath('data.gift_cards_owed', 0)
            ->assertJsonPath('data.deliverables', []);

        // One refunded: the later card taken back - each page saying so - the order still completed.
        $this->admin()->postJson(self::ORDERS."/{$order->id}/refunds", ['lines' => [['line' => $invoice->lines->sole()->id, 'quantity' => 1, 'unit_price' => 25]], 'reason' => 'One too many.', 'back' => 'credit'])->assertOk();
        $this->getJson(self::ORDERS."/{$order->id}")->assertJsonPath('data.gift_cards_sold.0.status', 'active')->assertJsonPath('data.gift_cards_sold.1.status', 'taken_back')->assertJsonPath('data.status', 'completed');
        $this->asCustomer($karim)->getJson(self::STORE."/account/orders/{$order->id}")->assertJsonPath('data.gift_cards_sold', [$mine($cards[0], false), $mine($cards[1], true)])->assertJsonPath('data.gift_cards_owed', 0);
    }

    /** Phase H2k: an order cancelled before it is paid owes no card. */
    public function test_a_cancelled_order_owes_no_gift_card(): void
    {
        $this->listed('Gift Card');
        $karim = $this->verifiedCustomer();
        $this->asCustomer($karim);
        $this->place($this->cartWith(['gift-card' => 3]), $this->order('75.00', ['delivery' => null, 'shipping_method_id' => null]))->assertCreated()
            ->assertJsonPath('data.gift_cards_owed', 3);
        $order = EcommerceOrder::sole();

        $this->admin()->postJson(self::ORDERS."/{$order->id}/cancel", ['reason' => 'Ordered by mistake.'])->assertOk();
        $this->asCustomer($karim)->getJson(self::STORE."/account/orders/{$order->id}")->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.gift_cards_sold', [])
            ->assertJsonPath('data.gift_cards_owed', 0);
        $this->assertSame(0, LoyaltyGiftCard::count());
    }

    public function test_with_a_product_that_ships_a_gift_card_is_neither_shipped_nor_delivered_and_one_taken_back_meanwhile_is_not_e_mailed(): void
    {
        $this->listed('Gift Card');

        // A mug and a gift card: the mug ships - its shipping charged - the card does not.
        $this->asCustomer(null);
        $cart = $this->cartWith(['ceramic-mug' => 1, 'gift-card' => 1]);
        $this->quote($cart, ['address' => ['country' => 'BD'], 'billing_country' => 'BD', 'delivery' => 'shipping', 'shipping_method_id' => $this->ids['Standard'], 'payment_method_id' => $this->ids['Bank Transfer']])->assertOk()
            ->assertJsonPath('data.needs_delivery', true)
            ->assertJsonPath('data.totals.grand_total', '38.00');
        $this->place($cart, $this->order('38.00'))->assertCreated();
        $order = EcommerceOrder::sole();
        $this->assertSame(['Ceramic Mug' => true, 'Gift Card' => false], $order->lines->where('kind', 'product')->mapWithKeys(fn ($line) => [$line->title => (bool) $line->shipped])->all());

        // Paid in full once confirmed: its card given, the order waiting for its mug to be sent - no digital product to deliver.
        $this->admin()->postJson(self::ORDERS."/{$order->id}/confirm")->assertOk();
        $this->postJson(self::ORDERS."/{$order->id}/payments", ['amount' => '38.00', 'payment_date' => '2026-12-19'])->assertOk();
        $this->assertSame(1, LoyaltyGiftCard::count());
        $this->getJson(self::ORDERS."/{$order->id}")->assertOk()
            ->assertJsonPath('data.status', 'processing')
            ->assertJsonPath('data.fulfilment_status', 'partially_fulfilled')
            ->assertJsonPath('data.deliverables', [])
            ->assertJsonPath('data.gift_cards_sold.0.status', 'active');
        Mail::assertSent(StoreOrderMail::class, fn (StoreOrderMail $mail) => $mail->order['kind'] === EcommerceOrderEmail::GIFT_CARDS_DELIVERED
            && $mail->mailSubject === 'Your gift card from your order EC-00001 at Rahman Shop is ready'
            && $mail->order['delivery_title'] === 'Your gift card'
            && str_ends_with($mail->order['delivery'], "\n\nGive the code when you pay with the card. Keep it safe: whoever has it can spend the card.")
            && str_contains($mail->render(), 'Your gift card from your order <strong>EC-00001</strong> is ready to use:'));

        // An e-mail whose cards were all taken back before it went is not sent, and says why.
        $email = EcommerceOrderEmail::where('kind', EcommerceOrderEmail::GIFT_CARDS_DELIVERED)->sole();
        $email->update(['status' => EcommerceOrderEmail::QUEUED]);
        LoyaltyGiftCard::query()->update(['taken_back_at' => now()]);
        app(StoreOrderMailer::class)->deliver($email->id, null, ['cards' => [LoyaltyGiftCard::sole()->id]]);
        $this->assertSame([EcommerceOrderEmail::FAILED, 'Its gift cards were taken back before it was sent.'], [$email->fresh()->status, $email->fresh()->error]);
    }

    /** As the business, no customer signed in. */
    private function admin(): static
    {
        $this->asCustomer(null);
        Sanctum::actingAs($this->user);

        return $this;
    }

    private function money(string $amount): string
    {
        return (new DocumentFormat('d M Y', 'comma_dot'))->money($amount, 'USD');
    }
}
