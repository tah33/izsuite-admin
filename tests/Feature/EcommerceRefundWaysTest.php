<?php

namespace Tests\Feature;

use App\Enums\SalesDocumentStatus;
use App\Models\User\EcommerceOrder;
use App\Models\User\EcommerceOrderDelivery;
use App\Models\User\EcommercePaymentMethod;
use App\Models\User\EcommerceRefund;
use App\Models\User\SalesDocument;
use App\Models\User\SalesPayment;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
 * A refund's other ways and their effects (Doc 19 section 19.33 - Phase
 * I2b): paid back by another of the business's methods, with why; a digital
 * product refunded in full losing its access, a partial refund keeping it;
 * and a paid order, credited in full by its refunds, cancelled with its
 * invoice kept.
 */
class EcommerceRefundWaysTest extends TestCase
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
        $this->travelTo('2026-11-29 10:00:00');
        $this->openStorefront([
            'Ceramic Mug'   => ['sale_price' => '8.00'],
            'Online Course' => ['sale_price' => '10.00', 'type' => 'digital', 'delivery_method' => 'external_link', 'delivery_instructions' => 'Join at https://course.example/rahman'],
            'Video Pack'    => ['sale_price' => '6.00', 'type' => 'digital', 'delivery_method' => 'external_link', 'delivery_instructions' => 'Watch at https://videos.example/rahman'],
        ]);
        foreach (['Ceramic Mug', 'Online Course', 'Video Pack'] as $name) {
            $this->listed($name);
        }
        $this->setUpCheckout();
    }

    /** An order of $products for $total, by $method (cash on delivery, into the Cash Box), confirmed and paid in full. */
    private function paidOrder(array $products, string $total, string $method = 'Cash on Delivery', array $fields = []): EcommerceOrder
    {
        $cart = $this->cartWith($products);
        $this->asCustomer(null)->withHeaders(['X-Cart-Token' => $cart])->postJson(self::STORE.'/checkout', $this->order($total, ['payment_method_id' => $this->ids[$method], ...$fields]))->assertCreated();
        $this->flushHeaders();
        Sanctum::actingAs($this->user);
        $order = EcommerceOrder::query()->latest('id')->firstOrFail();
        $this->postJson(self::ORDERS."/{$order->id}/confirm")->assertOk();
        $this->postJson(self::ORDERS."/{$order->id}/payments", ['amount' => $total, 'payment_date' => '2026-11-29'])->assertOk();

        return $order->refresh();
    }

    /** $order's invoice line of $title (or its delivery): its id. */
    private function lineOf(EcommerceOrder $order, string $title): int
    {
        $index = $order->lines->search(fn ($line) => $line->title === $title || ($title === 'delivery' && $line->kind === 'shipping'));

        return SalesDocument::query()->findOrFail($order->sales_document_id)->lines->values()[$index]->id;
    }

    private function refund(EcommerceOrder $order, array $lines, array $fields = []): TestResponse
    {
        Sanctum::actingAs($this->user);

        return $this->postJson(self::ORDERS."/{$order->id}/refunds", ['lines' => $lines, 'reason' => 'Not as described.', 'back' => 'method', ...$fields]);
    }

    public function test_a_refund_goes_back_by_another_of_the_businesss_methods_with_why(): void
    {
        $order = $this->paidOrder(['ceramic-mug' => 1], '13.00');
        $mug   = [['line' => $this->lineOf($order, 'Ceramic Mug'), 'quantity' => 1, 'unit_price' => 8]];
        $bank  = $this->ids['Bank Transfer'];

        // The business's active methods into accounts in the order's currency, each with its account.
        $this->getJson(self::ORDERS."/{$order->id}/refund")->assertOk()->assertJsonPath('data.methods.0', ['id' => $bank, 'name' => 'Bank Transfer', 'account' => 'City Bank'])->assertJsonCount(4, 'data.methods');

        $this->refund($order, $mug, ['back' => 'other'])->assertJsonValidationErrors(['payment_method_id' => 'Choose the method it goes back by.', 'method_reason' => 'Say why it goes back this way.']);
        EcommercePaymentMethod::query()->whereKey($this->ids['bKash'])->update(['is_active' => false]);
        $this->refund($order, $mug, ['back' => 'other', 'payment_method_id' => $this->ids['bKash'], 'method_reason' => 'Asked for bKash.'])
            ->assertJsonValidationErrors(['payment_method_id' => 'Choose one of your active payment methods, into an account in USD.']);
        $this->assertDatabaseCount('ecommerce_refunds', 0);

        $this->refund($order, $mug, ['back' => 'other', 'payment_method_id' => $bank, 'method_reason' => 'The customer has no cash at hand: paid into their bank.'])->assertOk()
            ->assertJsonPath('message', 'Refunded USD 8.00: USD 8.00 paid back by Bank Transfer. The customer is e-mailed.')
            ->assertJsonPath('data.refunds.0.method', 'Bank Transfer')
            ->assertJsonPath('data.refunds.0.method_reason', 'The customer has no cash at hand: paid into their bank.')
            ->assertJsonPath('data.payment_status', 'partially_refunded');

        $refund = EcommerceRefund::sole();
        $this->assertSame(['bank_transfer', 'The customer has no cash at hand: paid into their bank.'], [$refund->method_type, $refund->method_reason]);
        $this->assertDatabaseHas('sales_payments', ['id' => $refund->sales_payment_id, 'kind' => SalesPayment::REFUND, 'payment_account_id' => $refund->payment_account_id, 'method' => 'bank_transfer', 'amount' => '8.00']);
        $this->assertSame('City Bank', $refund->payment->account->name);
        $this->assertDatabaseHas('activity_logs', ['model_id' => $order->id, 'description' => "Refunded the order EC-00001: USD 8.00 credited by {$refund->creditNote->number}, USD 8.00 paid back by Bank Transfer (another method: The customer has no cash at hand: paid into their bank.) - Not as described."]);
    }

    public function test_a_digital_product_refunded_in_full_loses_its_access_and_a_partial_refund_keeps_it(): void
    {
        $order = $this->paidOrder(['online-course' => 1, 'video-pack' => 1], '16.00', 'Bank Transfer', ['delivery' => null, 'shipping_method_id' => null]);
        $deliveries = fn () => EcommerceOrderDelivery::query()->where('ecommerce_order_id', $order->id)->get()->keyBy(fn ($delivery) => $order->lines->firstWhere('id', $delivery->ecommerce_order_line_id)->title);
        $this->assertSame([EcommerceOrderDelivery::DELIVERED, EcommerceOrderDelivery::DELIVERED], [$deliveries()['Online Course']->status, $deliveries()['Video Pack']->status]);

        // Less than its price: a goodwill amount, the access kept.
        $this->refund($order, [['line' => $this->lineOf($order, 'Video Pack'), 'quantity' => 1, 'unit_price' => '2.00']])->assertOk()
            ->assertJsonPath('message', 'Refunded USD 2.00: USD 2.00 paid back by Bank Transfer. The customer is e-mailed.');
        $this->assertSame(EcommerceOrderDelivery::DELIVERED, $deliveries()['Video Pack']->status);

        // Its whole line: revoked, as Revoke does.
        $this->refund($order, [['line' => $this->lineOf($order, 'Online Course'), 'quantity' => 1, 'unit_price' => 10]])->assertOk()
            ->assertJsonPath('message', 'Refunded USD 10.00: USD 10.00 paid back by Bank Transfer. Access to Online Course is revoked. The customer is e-mailed.');
        $course = $deliveries()['Online Course'];
        $this->assertSame([EcommerceOrderDelivery::REVOKED, 'Refunded', $this->user->id], [$course->status, $course->revoke_reason, $course->revoked_by]);
        $this->assertSame(EcommerceOrderDelivery::DELIVERED, $deliveries()['Video Pack']->status);
        $this->assertDatabaseHas('activity_logs', ['model_id' => $order->id, 'description' => 'Refunded the order EC-00001: USD 10.00 credited by '.EcommerceRefund::query()->latest('id')->first()->creditNote->number.', USD 10.00 paid back by Bank Transfer, access to Online Course revoked - Not as described.']);

        // What is left of the video, now its whole line: revoked too.
        $this->refund($order, [['line' => $this->lineOf($order, 'Video Pack'), 'quantity' => 1, 'unit_price' => '4.00']])->assertOk()
            ->assertJsonPath('message', 'Refunded USD 4.00: USD 4.00 paid back by Bank Transfer. Access to Video Pack is revoked. The customer is e-mailed.')
            ->assertJsonPath('data.payment_status', 'refunded');
    }

    public function test_a_paid_order_credited_in_full_by_its_refunds_is_cancelled_with_its_invoice_kept(): void
    {
        $order  = $this->paidOrder(['ceramic-mug' => 1], '13.00');
        $mug    = ['line' => $this->lineOf($order, 'Ceramic Mug'), 'quantity' => 1, 'unit_price' => 8];
        $cancel = fn () => $this->postJson(self::ORDERS."/{$order->id}/cancel", ['reason' => 'The customer changed their mind.']);

        $cancel()->assertStatus(409)->assertJsonPath('message', "Payments settle part of order EC-00001's invoice, {$order->invoice->number}: refund them in full first (Refund), or reverse them in Sales, then cancel the order.");

        // The mug refunded, its delivery not: still refused.
        $this->refund($order, [$mug])->assertOk();
        $cancel()->assertStatus(409);

        // The rest kept as credit: credited in full, so cancelled - its invoice kept, not voided.
        $this->refund($order, [['line' => $this->lineOf($order, 'delivery'), 'quantity' => 1, 'unit_price' => 5]], ['back' => 'credit'])->assertOk();
        $cancel()->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.refunds.1.kept', '5.00');
        $this->assertSame(SalesDocumentStatus::Issued, SalesDocument::query()->findOrFail($order->sales_document_id)->status);
        $this->assertSame(2, SalesDocument::query()->where('source_id', $order->sales_document_id)->where('status', SalesDocumentStatus::Issued->value)->count());
    }
}
