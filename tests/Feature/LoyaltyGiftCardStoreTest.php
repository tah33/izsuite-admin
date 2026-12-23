<?php

namespace Tests\Feature;

use App\Mail\StoreOrderMail;
use App\Mail\StoreRefundMail;
use App\Models\Billing\Package;
use App\Models\Frontend\AppDependency;
use App\Models\Frontend\Application;
use App\Models\User\EcommerceOrder;
use App\Models\User\EcommerceRefund;
use App\Models\User\SalesDocument;
use App\Services\Documents\DocumentFormat;
use App\Support\EmailSentence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ChecksOutAStore;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\RunsAStorefront;
use Tests\Concerns\SignsInStoreCustomers;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase H2e: gift cards taken at the online store's checkout (section
 * 21.27) - each paying all it can at each quote, in the order given, or
 * refused saying why; checked again and taken as the order is placed, what
 * they leave paid by its method - none once they pay it all; linked to its
 * invoice as it is confirmed; given back as it is cancelled, confirmed or
 * not, and first by a refund paid back. Codes matching no card are limited
 * a minute.
 *
 * Two mugs ($16) and a towel ($3), shipped by Standard ($5): $24. Gift cards
 * A ($20) and B ($100) are active, C ($30) is not yet.
 */
class LoyaltyGiftCardStoreTest extends TestCase
{
    use ChecksOutAStore;
    use OffersSalesLite;
    use RefreshDatabase;
    use RunsAStorefront;
    use SignsInStoreCustomers;
    use SignsIntoBusinesses;

    private const CARDS = '/api/v1/loyalty/gift-cards';

    private const ORDERS = '/api/v1/ecommerce/orders';

    private const CART = ['ceramic-mug' => 2, 'tea-towel' => 1];

    private const UNKNOWN = 'ABCD-EFGH-JKLM-NPQR';

    /** @var array<string, array{id: int, code: string, number: string, last4: string}> */
    private array $cards = [];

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

        foreach (['A' => ['20', 'active'], 'B' => ['100', 'active'], 'C' => ['30', 'inactive']] as $name => [$value, $status]) {
            $card               = $this->postJson(self::CARDS, ['value' => $value, 'status' => $status])->assertCreated()->json('data');
            $this->cards[$name] = ['id' => $card['id'], 'code' => $card['code'], 'number' => $card['number'], 'last4' => $card['last4']];
        }
    }

    public function test_gift_cards_pay_all_they_can_at_checkout_and_are_taken_as_the_order_is_placed(): void
    {
        // A pays its $20 - its code however it is typed - and $4 is left to pay by the order's method.
        $this->quoted([strtolower(str_replace('-', '', $this->cards['A']['code']))])
            ->assertJsonPath('data.gift_cards', [$this->paying('A', '20.00', '0.00')])
            ->assertJsonPath('data.to_pay', '4.00')
            ->assertJsonPath('data.totals.grand_total', '24.00')
            ->assertJsonPath('data.chosen.payment_method_id', $this->ids['Bank Transfer'])
            ->assertJsonPath('data.checkout.gift_cards', true);
        // B after it pays the $4 left: no method is offered, none is needed.
        $this->quoted([$this->cards['A']['code'], $this->cards['B']['code']])
            ->assertJsonPath('data.gift_cards', [$this->paying('A', '20.00', '0.00'), $this->paying('B', '4.00', '96.00')])
            ->assertJsonPath('data.to_pay', '0.00')
            ->assertJsonPath('data.payment_methods', [])
            ->assertJsonPath('data.chosen.payment_method_id', null);
        // B first pays it all, leaving A nothing; a card not active, a code no card has and a card given twice are refused.
        $this->quoted([$this->cards['B']['code'], $this->cards['A']['code']])
            ->assertJsonPath('data.gift_cards', [$this->paying('B', '24.00', '76.00'), $this->refused('A', 'Your other gift cards pay the whole order already.')]);
        $this->quoted([$this->cards['C']['code'], self::UNKNOWN, $this->cards['A']['code'], $this->cards['A']['code']])
            ->assertJsonPath('data.gift_cards', [
                $this->refused('C', 'This gift card is not active yet.'),
                ['last4' => 'NPQR', 'amount' => '0.00', 'left' => null, 'problem' => 'No gift card has this code.'],
                $this->paying('A', '20.00', '0.00'),
                $this->refused('A', 'This gift card is in your order already.'),
            ])
            ->assertJsonPath('data.to_pay', '4.00');

        // Placed with A, the $4 left by bank transfer: A taken, the order partly paid.
        $key = $this->place($this->freshCart(), $this->order('24.00', ['gift_cards' => [$this->cards['A']['code']], 'expected_to_pay' => '4.00']))->assertCreated()
            ->assertJsonPath('data.gift_cards', [['last4' => $this->cards['A']['last4'], 'amount' => '20.00']])
            ->assertJsonPath('data.totals.gift_cards', '20.00')
            ->assertJsonPath('data.payment.name', 'Bank Transfer')
            ->assertJsonPath('data.to_pay', '4.00')
            ->json('data.key');
        $order = EcommerceOrder::sole();
        $this->assertSame(['20.00', 'partially_paid'], [(string) $order->gift_card_amount, $order->payment_status]);
        $this->assertSame('0.00', $this->balance('A'));
        $entry = $this->entries('A')[0];
        $this->assertSame(['redeemed', '-20.00', null, ['id' => $order->id, 'number' => 'EC-00001'], null], [$entry['type'], $entry['amount'], $entry['by'], $entry['order'], $entry['invoice']]);

        // Its log, page, payment and e-mail know what the card paid.
        $this->getJson(self::ORDERS."/{$order->id}/activity")->assertJsonPath('data.0.description', 'Online order EC-00001 placed on Rahman Shop by Karim Rahman, with a gift card paying USD 20.00');
        $this->getJson(self::ORDERS."/{$order->id}")->assertOk()
            ->assertJsonPath('data.gift_cards', [['card_id' => $this->cards['A']['id'], 'number' => $this->cards['A']['number'], 'last4' => $this->cards['A']['last4'], 'amount' => '20.00', 'given_back' => '0.00']])
            ->assertJsonPath('data.totals.gift_cards', '20.00');
        $this->getJson(self::ORDERS."/{$order->id}/payment")->assertOk()->assertJsonPath('data.balance', '4.00');
        Mail::assertSent(StoreOrderMail::class, fn (StoreOrderMail $mail) => ($mail->order['totals']['Paid by Gift Card'] ?? null) === '−'.$this->money('20.00')
            && $mail->order['payment_note'] === "Pay {$this->money('4.00')}, with your order number, EC-00001, as the payment's reference.");
        $this->asCustomer(null)->getJson(self::STORE."/orders/{$key}")->assertOk()->assertJsonPath('data.gift_cards.0.amount', '20.00')->assertJsonPath('data.to_pay', '4.00');

        // Paid in part, it is edited no more.
        $this->admin()->putJson(self::ORDERS."/{$order->id}/discount", ['type' => 'amount', 'value' => 2, 'reason' => 'Goodwill'])
            ->assertStatus(409)->assertJsonPath('message', 'Order EC-00001 can no longer be edited: part of it is paid.');

        // Confirmed: A pays its invoice, linked to it now - it owes the $4.
        $this->postJson(self::ORDERS."/{$order->id}/confirm")->assertOk()->assertJsonPath('data.invoice.balance_due', '4.00')->assertJsonPath('data.payment_status', 'partially_paid');
        $invoice = SalesDocument::sole();
        $this->assertSame(['20.00', '4.00', 'partially_paid'], [(string) $invoice->gift_card_amount, (string) $invoice->balance_due, $invoice->payment_status]);
        $this->assertSame(['id' => $invoice->id, 'number' => $invoice->number], $this->entries('A')[0]['invoice']);

        // The $4 paid: the order is paid.
        $this->postJson(self::ORDERS."/{$order->id}/payments", ['amount' => '4.00', 'payment_date' => '2026-11-27'])->assertOk();
        $this->assertSame(['paid', 'paid'], [$order->fresh()->payment_status, $invoice->fresh()->payment_status]);
        // Doc 21 Phase H2f: what is left to pay follows its invoice - nothing now.
        $this->asCustomer(null)->getJson(self::STORE."/orders/{$key}")->assertOk()->assertJsonPath('data.to_pay', '0.00');
    }

    public function test_an_order_its_gift_cards_pay_in_full_takes_no_payment_method_and_is_paid(): void
    {
        $both = ['payment_method_id' => null, 'gift_cards' => [$this->cards['A']['code'], $this->cards['B']['code']]];

        // Refused, nothing taken: a card that cannot pay, what is left to pay changed since it was shown, or not shown at all.
        $this->place($this->freshCart(), $this->order('24.00', [...$both, 'gift_cards' => [$this->cards['C']['code']], 'expected_to_pay' => '24.00']))
            ->assertUnprocessable()->assertJsonValidationErrors(['gift_cards.0' => 'This gift card is not active yet.']);
        $this->place($this->freshCart(), $this->order('24.00', [...$both, 'expected_to_pay' => '4.00']))
            ->assertStatus(409)->assertJsonPath('message', 'Your gift cards now leave USD 0.00 to pay: review your order, then place it again.');
        $this->place($this->freshCart(), $this->order('24.00', $both))->assertUnprocessable()->assertJsonValidationErrors(['expected_to_pay' => 'Review your order before placing it.']);
        $this->assertDatabaseCount('ecommerce_orders', 0);
        $this->assertSame(['20.00', '100.00'], [$this->balance('A'), $this->balance('B')]);

        // Placed: paid by its gift cards, by no method - its e-mail says nothing is left to pay.
        $this->place($this->freshCart(), $this->order('24.00', [...$both, 'expected_to_pay' => '0.00']))->assertCreated()
            ->assertJsonPath('data.payment.name', 'Gift card')
            ->assertJsonPath('data.payment.type', 'gift_card')
            ->assertJsonPath('data.to_pay', '0.00');
        $order = EcommerceOrder::sole();
        $this->assertSame(['paid', null, '24.00'], [$order->payment_status, $order->ecommerce_payment_method_id, (string) $order->gift_card_amount]);
        $this->assertSame(['0.00', '96.00'], [$this->balance('A'), $this->balance('B')]);
        Mail::assertSent(StoreOrderMail::class, fn (StoreOrderMail $mail) => $mail->order['payment_note'] === 'Your gift cards pay for it: nothing is left to pay.');

        // Confirmed: they pay its invoice, and the order stays paid - asking no payment.
        $this->admin()->postJson(self::ORDERS."/{$order->id}/confirm")->assertOk()->assertJsonPath('data.invoice.balance_due', '0.00')->assertJsonPath('data.payment_status', 'paid');
        $this->assertSame(['paid', '24.00'], [SalesDocument::sole()->payment_status, (string) SalesDocument::sole()->gift_card_amount]);
        $this->getJson(self::ORDERS."/{$order->id}/payment")->assertStatus(409)->assertJsonPath('message', 'Order EC-00001 is paid already.');
    }

    public function test_a_cancelled_order_gives_its_gift_cards_back_confirmed_or_not(): void
    {
        $this->place($this->freshCart(), $this->order('24.00', ['gift_cards' => [$this->cards['A']['code']], 'expected_to_pay' => '4.00']))->assertCreated();
        $first = EcommerceOrder::sole();

        // Cancelled before it is confirmed: all of it given back, the entry naming the order - and its e-mail saying so.
        $this->admin()->postJson(self::ORDERS."/{$first->id}/cancel", ['reason' => 'Asked to.'])->assertOk();
        $this->assertSame('20.00', $this->balance('A'));
        $back = $this->entries('A')[0];
        $this->assertSame(['restored', '20.00', 'Online order EC-00001 cancelled', 'EC-00001', null], [$back['type'], $back['amount'], $back['reason'], $back['order']['number'], $back['invoice']]);
        Mail::assertSent(StoreOrderMail::class, fn (StoreOrderMail $mail) => $mail->order['payment_note'] === 'There is nothing to pay for it. What your gift cards paid is back on them.');

        // Placed again, paid by A and B, confirmed and cancelled: both given back, its invoice voided.
        $this->place($this->freshCart(), $this->order('24.00', ['payment_method_id' => null, 'gift_cards' => [$this->cards['A']['code'], $this->cards['B']['code']], 'expected_to_pay' => '0.00']))->assertCreated();
        $second = EcommerceOrder::latest('id')->first();
        $this->admin()->postJson(self::ORDERS."/{$second->id}/confirm")->assertOk();
        $this->postJson(self::ORDERS."/{$second->id}/cancel", ['reason' => 'Out of stock.'])->assertOk();
        $invoice = $second->fresh()->invoice;
        $this->assertSame(['void', '0.00'], [$invoice->status->value, (string) $invoice->gift_card_amount]);
        $this->assertSame(['20.00', '100.00'], [$this->balance('A'), $this->balance('B')]);
        $back = $this->entries('B')[0];
        $this->assertSame(['restored', '4.00', 'Online order EC-00002 cancelled', ['id' => $invoice->id, 'number' => $invoice->number]], [$back['type'], $back['amount'], $back['reason'], $back['invoice']]);
    }

    public function test_a_refund_paid_back_goes_to_the_gift_cards_first_and_one_kept_as_credit_does_not(): void
    {
        $key   = $this->place($this->freshCart(), $this->order('24.00', ['gift_cards' => [$this->cards['A']['code']], 'expected_to_pay' => '4.00']))->assertCreated()->json('data.key');
        $order = EcommerceOrder::sole();
        $this->admin()->postJson(self::ORDERS."/{$order->id}/confirm")->assertOk();
        $this->postJson(self::ORDERS."/{$order->id}/payments", ['amount' => '4.00', 'payment_date' => '2026-11-27'])->assertOk();
        $lines = SalesDocument::sole()->lines->values();
        $mug   = ['line' => $lines[0]->id, 'quantity' => 1, 'unit_price' => 8];

        // What could go back: the card's $20 first, then the $4 paid by bank transfer.
        $this->getJson(self::ORDERS."/{$order->id}/refund")->assertOk()->assertJsonPath('data.gift_cards', '20.00')->assertJsonPath('data.cash', '4.00');
        $this->postJson(self::ORDERS."/{$order->id}/refund/quote", ['lines' => [$mug]])->assertOk()
            ->assertJsonPath('data', ['total' => '8.00', 'tax_total' => '0.00', 'gift_cards' => '8.00', 'back' => '0.00']);

        // Paid back by its own way: a mug's $8 goes back to the card - no money.
        $this->refund($order, [$mug], 'method')->assertOk()
            ->assertJsonPath('message', 'Refunded USD 8.00: USD 8.00 given back to gift card '.$this->cards['A']['number'].'. The customer is e-mailed.')
            ->assertJsonPath('data.refunds.0.gift_cards_back', '8.00')
            ->assertJsonPath('data.refunds.0.gift_cards', [['number' => $this->cards['A']['number'], 'last4' => $this->cards['A']['last4'], 'amount' => '8.00']])
            ->assertJsonPath('data.refunds.0.refunded', '0.00')
            ->assertJsonPath('data.refunds.0.kept', '0.00')
            ->assertJsonPath('data.gift_cards.0.given_back', '8.00');
        $this->assertSame('8.00', $this->balance('A'));
        $this->assertSame(['restored', '8.00', 'Refunded with CN-00001', 'EC-00001'], [$this->entries('A')[0]['type'], $this->entries('A')[0]['amount'], $this->entries('A')[0]['reason'], $this->entries('A')[0]['order']['number']]);
        $this->assertDatabaseHas('activity_logs', ['model_id' => $order->id, 'description' => 'Refunded the order EC-00001: USD 8.00 credited by CN-00001, USD 8.00 given back to gift card '.$this->cards['A']['number'].', nothing paid back - Chipped mug.']);
        Mail::assertSent(StoreRefundMail::class, fn (StoreRefundMail $mail) => array_map(EmailSentence::text(...), $mail->refund['went']) === [$this->money('8.00').' is back on your gift card ••••'.$this->cards['A']['last4'].'.']);

        // Kept as credit: nothing goes back to the card.
        $this->refund($order, [['line' => $lines[1]->id, 'quantity' => 1, 'unit_price' => 3]], 'credit')->assertOk()
            ->assertJsonPath('data.refunds.1.gift_cards_back', '0.00')
            ->assertJsonPath('data.refunds.1.kept', '3.00');
        $this->assertSame('8.00', $this->balance('A'));

        // The other mug and the delivery paid back: the $12 left on the card's payment goes back to it, the $1 more in money - the credit kept stays.
        $this->refund($order, [$mug, ['line' => $lines[2]->id, 'quantity' => 1, 'unit_price' => 5]], 'method')->assertOk()
            ->assertJsonPath('message', 'Refunded USD 13.00: USD 12.00 given back to gift card '.$this->cards['A']['number'].', USD 1.00 paid back by Bank Transfer. The customer is e-mailed.')
            ->assertJsonPath('data.refunds.2.total', '13.00')
            ->assertJsonPath('data.refunds.2.gift_cards_back', '12.00')
            ->assertJsonPath('data.refunds.2.refunded', '1.00')
            ->assertJsonPath('data.refunds.2.method', 'Bank Transfer')
            ->assertJsonPath('data.refunds.2.kept', '0.00');
        $this->assertSame('20.00', $this->balance('A'));
        $this->asCustomer(null)->getJson(self::STORE."/orders/{$key}")->assertJsonPath('data.refunds.2.gift_cards_back', '12.00');

        // Its refund receipt - it paid money back - says what went back to the card.
        Http::fake(['*/forms/chromium/convert/html' => Http::response('%PDF-1.7 fake', 200, ['Content-Type' => 'application/pdf'])]);
        $refund = EcommerceRefund::query()->latest('id')->first();
        $this->admin()->get(self::ORDERS."/{$order->id}/refunds/{$refund->id}/pdf", ['Accept' => 'application/json'])->assertOk();
        [$request] = Http::recorded()->last();
        $html = (string) collect($request->data())->firstWhere('filename', 'index.html')['contents'];
        foreach (['Back to Gift Cards', $this->money('12.00').' (••••'.$this->cards['A']['last4'].')', 'Paid Back By', 'Bank Transfer'] as $words) {
            $this->assertStringContainsString($words, $html);
        }
    }

    public function test_a_gift_card_does_not_pay_for_gift_cards(): void
    {
        // Doc 21 Phase H2j: an order buying gift cards takes none - a card's value is moved by no other card.
        $this->items['Gift Card'] = $this->business->items()->create(['type' => 'gift_card', 'unit' => 'Card', 'usage' => 'sales', 'name' => 'Gift Card', 'sale_price' => '25.00']);
        $this->listed('Gift Card');
        $why = 'A gift card does not pay for gift cards: pay for this order another way.';
        $this->asCustomer(null);
        $cart = $this->cartWith(['ceramic-mug' => 1, 'gift-card' => 1]);

        $this->quote($cart, [
            'address' => ['country' => 'BD'], 'billing_country' => 'BD', 'delivery' => 'shipping', 'shipping_method_id' => $this->ids['Standard'],
            'payment_method_id' => $this->ids['Bank Transfer'], 'gift_cards' => [$this->cards['B']['code']],
        ])->assertOk()
            ->assertJsonPath('data.gift_cards', [$this->refused('B', $why)])
            ->assertJsonPath('data.totals.grand_total', '38.00');

        // Placed with it anyway: refused, nothing taken.
        $this->place($cart, $this->order('38.00', ['gift_cards' => [$this->cards['B']['code']], 'expected_to_pay' => '38.00']))
            ->assertUnprocessable()->assertJsonValidationErrors(['gift_cards.0' => $why]);
        $this->assertDatabaseCount('ecommerce_orders', 0);
        $this->assertSame('100.00', $this->balance('B'));
    }

    public function test_codes_matching_no_card_are_limited_a_minute_at_a_store(): void
    {
        // Ten codes matching no card - checkout's page drops each refused, so a code is not counted again.
        foreach (range(1, 2) as $time) {
            $this->quoted(array_map(fn (int $at) => "ABCD-EFGH-JKLM-{$time}{$at}PQ", range(2, 6)))->assertJsonPath('data.gift_cards.4.problem', 'No gift card has this code.');
        }

        // The minute's tries spent: no code is looked up, not even a card's.
        $this->quoted([$this->cards['A']['code']])
            ->assertJsonPath('data.gift_cards.0.problem', 'Too many gift card codes were tried: wait a minute, then try again.')
            ->assertJsonPath('data.to_pay', '24.00');

        // A minute on, it is.
        $this->travel(61)->seconds();
        $this->quoted([$this->cards['A']['code']])->assertJsonPath('data.gift_cards', [$this->paying('A', '20.00', '0.00')]);

        // Loyalty off, gift cards are taken no more.
        $this->admin()->postJson('/api/v1/apps/loyalty/deactivate')->assertOk();
        $this->quoted([$this->cards['A']['code']])->assertJsonPath('data.gift_cards.0.problem', 'Gift cards are not taken at this store.')->assertJsonPath('data.to_pay', '24.00')
            ->assertJsonPath('data.checkout.gift_cards', false);
    }

    /** The cart quoted with $codes, shipped by Standard and paid by bank transfer - as a guest. */
    private function quoted(array $codes): TestResponse
    {
        return $this->quote($this->freshCart(), [
            'address' => ['country' => 'BD'], 'billing_country' => 'BD', 'delivery' => 'shipping', 'shipping_method_id' => $this->ids['Standard'],
            'payment_method_id' => $this->ids['Bank Transfer'], 'gift_cards' => $codes,
        ])->assertOk();
    }

    /** A quote's line for card $name paying $amount, with $left on it after. */
    private function paying(string $name, string $amount, string $left): array
    {
        return ['last4' => $this->cards[$name]['last4'], 'amount' => $amount, 'left' => $left, 'problem' => null];
    }

    /** A quote's line for card $name refused, saying $why. */
    private function refused(string $name, string $why): array
    {
        return ['last4' => $this->cards[$name]['last4'], 'amount' => '0.00', 'left' => null, 'problem' => $why];
    }

    private function refund(EcommerceOrder $order, array $lines, string $back): TestResponse
    {
        return $this->admin()->postJson(self::ORDERS."/{$order->id}/refunds", ['lines' => $lines, 'reason' => 'Chipped mug.', 'back' => $back]);
    }

    /** Card $name's balance, as the business sees it. */
    private function balance(string $name): string
    {
        return $this->admin()->getJson(self::CARDS."/{$this->cards[$name]['id']}")->assertOk()->json('data.balance');
    }

    /** Card $name's history, the latest first. */
    private function entries(string $name): array
    {
        return $this->admin()->getJson(self::CARDS."/{$this->cards[$name]['id']}/entries")->assertOk()->json('data');
    }

    /** As the business, no customer signed in. */
    private function admin(): static
    {
        $this->asCustomer(null);
        Sanctum::actingAs($this->user);

        return $this;
    }

    /** A guest's new cart of two mugs and a towel. */
    private function freshCart(): string
    {
        $this->asCustomer(null);

        return $this->cartWith(self::CART);
    }

    private function money(string $amount): string
    {
        return (new DocumentFormat('d M Y', 'comma_dot'))->money($amount, 'USD');
    }
}
