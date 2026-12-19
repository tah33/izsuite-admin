<?php

namespace Tests\Feature;

use App\Enums\DocumentType;
use App\Mail\StoreRefundMail;
use App\Models\User\EcommerceOrder;
use App\Models\User\EcommerceOrderEmail;
use App\Models\User\EcommerceRefund;
use App\Models\User\EcommerceReturn;
use App\Models\User\SalesDocument;
use App\Models\User\SalesPayment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\AsksForReturns;
use Tests\Concerns\ChecksOutAStore;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\RunsAStorefront;
use Tests\Concerns\SignsInStoreCustomers;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Refunding an online order (Doc 19 section 19.33 - Phase I2a), under Process
 * Refunds: from one of its received returns, or from the order itself - each
 * invoice line by how many and at what price, never more than is left to
 * credit - as a credit note of its invoice issued at once; paid back out of
 * the account its payment went into, or kept as the customer's credit, or
 * taking off what it owes. The order's payment status follows, the return is
 * Completed, the customer e-mailed and the order's log told.
 */
class EcommerceRefundsTest extends TestCase
{
    use AsksForReturns;
    use ChecksOutAStore;
    use OffersSalesLite;
    use RefreshDatabase;
    use RunsAStorefront;
    use SignsInStoreCustomers;
    use SignsIntoBusinesses;

    protected function setUp(): void
    {
        parent::setUp();

        $this->openReturnsStore();
    }

    /** $order paid $amount, in full when not given, into the Cash Box its method takes money into. */
    private function pay(EcommerceOrder $order, string $amount = '28.00'): void
    {
        Sanctum::actingAs($this->user);
        $this->postJson(self::ORDERS."/{$order->id}/payments", ['amount' => $amount, 'payment_date' => now()->toDateString()])->assertOk();
    }

    /** $order's invoice lines by what they are: [Ceramic Mug, Tea Towel, E-Book, delivery] => id. */
    private function invoiceLines(EcommerceOrder $order): array
    {
        $lines = SalesDocument::query()->findOrFail($order->refresh()->sales_document_id)->lines->values();

        return ['mug' => $lines[0]->id, 'towel' => $lines[1]->id, 'ebook' => $lines[2]->id, 'delivery' => $lines[3]->id];
    }

    private function refund(EcommerceOrder $order, array $lines, array $fields = []): TestResponse
    {
        Sanctum::actingAs($this->user);

        return $this->postJson(self::ORDERS."/{$order->id}/refunds", ['lines' => $lines, 'reason' => 'Chipped mug.', 'back' => 'method', ...$fields]);
    }

    /** A return of one of $order's mugs - asked for, approved and received resellable: its id. */
    private function received(EcommerceOrder $order): int
    {
        $id = $this->asked($order);
        Sanctum::actingAs($this->user);
        $this->postJson(self::RETURNS."/{$id}/approve")->assertOk();
        $this->postJson(self::RETURNS."/{$id}/receive", ['received_on' => self::TODAY, 'lines' => [['id' => EcommerceReturn::query()->findOrFail($id)->lines->sole()->id, 'condition' => 'resellable']]])->assertOk();

        return $id;
    }

    private function memberName(): string
    {
        return trim("{$this->user->first_name} {$this->user->last_name}");
    }

    public function test_a_received_return_is_refunded_by_the_orders_own_method_and_the_customer_emailed(): void
    {
        $order = $this->placed();
        $this->pay($order);
        $this->ship($order);
        $id    = $this->received($order);
        $lines = $this->invoiceLines($order);

        // Where it starts: every invoice line with what is left, the return's mug filled in, and what can go back by which method.
        Sanctum::actingAs($this->user);
        $this->getJson(self::ORDERS."/{$order->id}/refund?return_id={$id}")->assertOk()
            ->assertJsonPath('data.return.number', 'RMA-00001')
            ->assertJsonPath('data.lines.0', ['line' => $lines['mug'], 'kind' => 'product', 'title' => 'Ceramic Mug', 'quantity' => '2.000', 'unit_price' => '8.00', 'left' => '16.00', 'asked' => '1.000'])
            ->assertJsonPath('data.lines.2.title', 'E-Book')
            ->assertJsonPath('data.lines.3.kind', 'delivery')
            ->assertJsonPath('data.lines.3.asked', '0.000')
            ->assertJsonPath('data.cash', '28.00')
            ->assertJsonPath('data.method', 'Cash on Delivery')
            ->assertJsonPath('data.account', 'Cash Box');
        $this->postJson(self::ORDERS."/{$order->id}/refund/quote", ['lines' => [['line' => $lines['mug'], 'quantity' => 1, 'unit_price' => 8]]])->assertOk()
            ->assertJsonPath('data', ['total' => '8.00', 'tax_total' => '0.00', 'gift_cards' => '0.00', 'back' => '8.00']);

        // Refused: no reason, more than was invoiced, above its price.
        $mug = ['line' => $lines['mug'], 'quantity' => 1, 'unit_price' => 8];
        $this->refund($order, [$mug], ['reason' => ''])->assertJsonValidationErrors(['reason' => 'Say why: it is kept with the refund and its credit note.']);
        $this->refund($order, [[...$mug, 'quantity' => 3]])->assertJsonValidationErrors(['lines.0.quantity' => 'More than was invoiced: 2.']);
        $this->refund($order, [[...$mug, 'unit_price' => 9]])->assertJsonValidationErrors(['lines.0.unit_price' => 'More than it was invoiced at: 8.00.']);
        $this->assertDatabaseCount('ecommerce_refunds', 0);

        $this->refund($order, [$mug], ['return_id' => $id])->assertOk()
            ->assertJsonPath('message', 'Refunded USD 8.00: USD 8.00 paid back by Cash on Delivery. The customer is e-mailed.')
            ->assertJsonPath('data.payment_status', 'partially_refunded')
            // What came back still counts once its return is completed by the refund.
            ->assertJsonPath('data.fulfilment_status', 'partially_returned')
            ->assertJsonPath('data.refundable', true)
            ->assertJsonPath('data.refunds.0.total', '8.00')
            ->assertJsonPath('data.refunds.0.refunded', '8.00')
            ->assertJsonPath('data.refunds.0.kept', '0.00')
            ->assertJsonPath('data.refunds.0.method', 'Cash on Delivery')
            ->assertJsonPath('data.refunds.0.reason', 'Chipped mug.')
            ->assertJsonPath('data.refunds.0.by', $this->memberName())
            ->assertJsonPath('data.refunds.0.return', ['id' => $id, 'number' => 'RMA-00001']);

        // Underneath: an issued credit note of the invoice, and a customer refund out of the Cash Box.
        $refund = EcommerceRefund::sole();
        $note   = SalesDocument::query()->findOrFail($refund->credit_note_id);
        $this->assertSame([DocumentType::CreditNote, 'issued', $order->refresh()->sales_document_id, '8.00'], [$note->type, $note->status->value, (int) $note->source_id, (string) $note->grand_total]);
        $this->assertDatabaseHas('sales_payments', ['id' => $refund->sales_payment_id, 'kind' => SalesPayment::REFUND, 'sales_document_id' => $note->id, 'amount' => '8.00']);
        $this->assertDatabaseHas('activity_logs', ['model_id' => $order->id, 'description' => "Refunded the return RMA-00001 of the order EC-00001: USD 8.00 credited by {$note->number}, USD 8.00 paid back by Cash on Delivery - Chipped mug."]);

        Mail::assertSent(StoreRefundMail::class, function (StoreRefundMail $mail) {
            $mail->assertSeeInText('We have refunded USD 8.00 of your order EC-00001 for your return RMA-00001. It covers:');
            $mail->assertSeeInText('1 × Ceramic Mug');
            $mail->assertSeeInText('USD 8.00 is paid back to you by Cash on Delivery.');
            $mail->assertDontSeeInText('Chipped mug.');

            return $mail->hasTo('Karim@Example.test') && $mail->mailSubject === 'Your refund for order EC-00001';
        });
        $this->assertDatabaseHas('ecommerce_order_emails', ['ecommerce_order_id' => $order->id, 'kind' => EcommerceOrderEmail::REFUND_COMPLETED, 'status' => EcommerceOrderEmail::SENT]);

        // The return is Completed, its refund on its View - and refunded once.
        $this->getJson(self::RETURNS."/{$id}")->assertJsonPath('data.status', 'completed')->assertJsonPath('data.refund.credit_note.number', $note->number);
        $this->getJson(self::ORDERS."/{$order->id}/refund?return_id={$id}")->assertStatus(409)->assertJsonPath('message', 'Return RMA-00001 was refunded already.');
        $this->refund($order, [$mug], ['return_id' => $id])->assertStatus(409);

        // The customer's page lists it - never the reason.
        $this->page()->assertJsonPath('data.payment_status', 'partially_refunded')
            ->assertJsonPath('data.returns.0.status', 'completed')
            ->assertJsonPath('data.refunds', [['at' => now()->toIso8601String(), 'total' => '8.00', 'refunded' => '8.00', 'gift_cards_back' => '0.00', 'kept' => '0.00', 'method' => 'Cash on Delivery']]);
    }

    public function test_the_order_itself_is_refunded_taking_off_what_it_owes_or_kept_as_credit(): void
    {
        $order = $this->placed();
        $lines = $this->invoiceLines($order);

        // Nothing paid yet: the e-book and the delivery come off what it owes, nothing paid back.
        Sanctum::actingAs($this->user);
        $this->getJson(self::ORDERS."/{$order->id}/refund")->assertOk()->assertJsonPath('data.return', null)->assertJsonPath('data.cash', '0.00')->assertJsonPath('data.method', null);
        $this->postJson(self::ORDERS."/{$order->id}/refund/quote", ['lines' => [['line' => $lines['ebook'], 'quantity' => 1, 'unit_price' => 4]]])->assertJsonPath('data.back', '0.00');
        $this->refund($order, [['line' => $lines['ebook'], 'quantity' => 1, 'unit_price' => 4], ['line' => $lines['delivery'], 'quantity' => 1, 'unit_price' => 5]], ['reason' => 'The e-book link never worked.'])->assertOk()
            ->assertJsonPath('message', 'Refunded USD 9.00: nothing paid back. The customer is e-mailed.')
            ->assertJsonPath('data.payment_status', 'unpaid')
            ->assertJsonPath('data.invoice.balance_due', '19.00')
            ->assertJsonPath('data.refunds.0.refunded', '0.00')
            ->assertJsonPath('data.refunds.0.kept', '0.00')
            ->assertJsonPath('data.refunds.0.method', null);
        Mail::assertSent(StoreRefundMail::class, function (StoreRefundMail $mail) {
            $mail->assertSeeInText('USD 9.00 is taken off what your order still owed.');
            $mail->assertDontSeeInText('paid back to you');

            return true;
        });

        // Paid the rest, a goodwill amount on the towel kept as credit: still Paid.
        $this->pay($order, '19.00');
        $this->refund($order, [['line' => $lines['towel'], 'quantity' => 1, 'unit_price' => '1.50']], ['reason' => 'Faded colours.', 'back' => 'credit'])->assertOk()
            ->assertJsonPath('message', 'Refunded USD 1.50: nothing paid back, USD 1.50 kept as the customer\'s credit. The customer is e-mailed.')
            ->assertJsonPath('data.payment_status', 'paid')
            ->assertJsonPath('data.refunds.1.kept', '1.50');
        Mail::assertSent(StoreRefundMail::class, fn (StoreRefundMail $mail) => str_contains($mail->render(), 'USD 1.50</strong> is kept as credit with us'));

        // What is left of the towel: never more than its invoice line, less what was credited.
        $this->refund($order, [['line' => $lines['towel'], 'quantity' => 1, 'unit_price' => 3]])->assertJsonValidationErrors(['lines.0.quantity' => 'Only USD 1.50 of this line is left to credit.']);
    }

    public function test_a_part_paid_order_pays_back_only_what_the_credit_leaves_over_what_it_owes(): void
    {
        $order = $this->placed();
        $this->pay($order, '20.00');
        $mugs = [['line' => $this->invoiceLines($order)['mug'], 'quantity' => 2, 'unit_price' => 8]];

        // 20.00 of 28.00 paid: of a 16.00 credit, 8.00 takes off what it owes, 8.00 goes back.
        Sanctum::actingAs($this->user);
        $this->postJson(self::ORDERS."/{$order->id}/refund/quote", ['lines' => $mugs])->assertJsonPath('data', ['total' => '16.00', 'tax_total' => '0.00', 'gift_cards' => '0.00', 'back' => '8.00']);
        $this->refund($order, $mugs)->assertOk()
            ->assertJsonPath('data.payment_status', 'partially_refunded')
            ->assertJsonPath('data.invoice.balance_due', '0.00')
            ->assertJsonPath('data.refunds.0.refunded', '8.00')
            ->assertJsonPath('data.refunds.0.kept', '0.00');
        Mail::assertSent(StoreRefundMail::class, function (StoreRefundMail $mail) {
            $mail->assertSeeInText('USD 8.00 is paid back to you by Cash on Delivery.');
            $mail->assertSeeInText('USD 8.00 is taken off what your order still owed.');

            return true;
        });
    }

    public function test_a_full_refund_leaves_the_order_refunded_and_nothing_left_to_refund(): void
    {
        $order = $this->placed();
        $this->pay($order);
        $lines  = $this->invoiceLines($order);
        $status = $order->refresh()->status;

        $this->refund($order, [
            ['line' => $lines['mug'], 'quantity' => 2, 'unit_price' => 8], ['line' => $lines['towel'], 'quantity' => 1, 'unit_price' => 3],
            ['line' => $lines['ebook'], 'quantity' => 1, 'unit_price' => 4], ['line' => $lines['delivery'], 'quantity' => 1, 'unit_price' => 5],
        ], ['reason' => 'Changed their mind before it was sent.'])->assertOk()
            ->assertJsonPath('data.payment_status', 'refunded')
            ->assertJsonPath('data.status', $status)
            ->assertJsonPath('data.refundable', false)
            ->assertJsonPath('data.refunds.0.refunded', '28.00');

        $this->getJson(self::ORDERS."/{$order->id}/refund")->assertStatus(409)->assertJsonPath('message', "Order EC-00001's invoice, {$order->invoice->number}, has been credited in full already: there is nothing left to refund.");
        $this->refund($order, [['line' => $lines['mug'], 'quantity' => 1, 'unit_price' => 8]])->assertStatus(409);
    }

    public function test_refunds_are_made_under_process_refunds_at_the_members_locations_once_the_order_is_confirmed(): void
    {
        $cart = $this->cartWith(['ceramic-mug' => 1]);
        $this->asCustomer(null)->withHeaders(['X-Cart-Token' => $cart])->postJson(self::STORE.'/checkout', $this->order('13.00', ['payment_method_id' => $this->ids['Cash on Delivery']]))->assertCreated();
        $this->flushHeaders();
        $pending = EcommerceOrder::query()->latest('id')->firstOrFail();

        // Not confirmed: no invoice to credit.
        Sanctum::actingAs($this->user);
        $this->getJson(self::ORDERS."/{$pending->id}")->assertJsonPath('data.refundable', false)->assertJsonPath('data.refunds', []);
        $this->getJson(self::ORDERS."/{$pending->id}/refund")->assertStatus(409)->assertJsonPath('message', 'Order EC-00001 has no issued invoice: only a confirmed order is refunded.');

        $order = $this->placed();
        $line  = $this->invoiceLines($order)['mug'];
        $body  = ['lines' => [['line' => $line, 'quantity' => 1, 'unit_price' => 8]], 'reason' => 'Goodwill.', 'back' => 'method'];
        $this->getJson(self::ORDERS."/{$order->id}")->assertJsonPath('data.refundable', true);

        Sanctum::actingAs($this->member(['ecommerce.orders.view', 'ecommerce.returns.process']));
        $this->getJson(self::ORDERS."/{$order->id}/refund")->assertForbidden();
        $this->postJson(self::ORDERS."/{$order->id}/refunds", $body)->assertForbidden();

        $elsewhere = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Chattogram', 'code' => 'CTG']);
        Sanctum::actingAs($this->member(['ecommerce.orders.view', 'ecommerce.refunds.process'], [$elsewhere->id]));
        $this->getJson(self::ORDERS."/{$order->id}/refund")->assertNotFound();
        $this->postJson(self::ORDERS."/{$order->id}/refunds", $body)->assertNotFound();

        Sanctum::actingAs($this->member(['ecommerce.orders.view', 'ecommerce.refunds.process']));
        $this->postJson(self::ORDERS."/{$order->id}/refunds", $body)->assertOk()->assertJsonPath('data.refunds.0.total', '8.00');
    }
}
