<?php

namespace Tests\Feature;

use App\Models\User\EcommerceFulfilment;
use App\Models\User\EcommerceOrder;
use App\Models\User\EcommerceReturn;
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
 * eCommerce's documents on the Documents page (Doc 19 section 19.39 - Phase
 * J2a): an eCommerce source listing its orders - each a row of its own, for
 * whoever may view orders - and the invoices and credit notes they make, each
 * saying its order and storefront, a refunded return's credit note its return
 * too. They are sales documents still: Sales' source lists them as well.
 */
class EcommerceDocumentsTest extends TestCase
{
    use AsksForReturns;
    use ChecksOutAStore;
    use OffersSalesLite;
    use RefreshDatabase;
    use RunsAStorefront;
    use SignsInStoreCustomers;
    use SignsIntoBusinesses;

    private const DOCUMENTS = '/api/v1/documents';

    protected function setUp(): void
    {
        parent::setUp();

        $this->openReturnsStore();
    }

    /**
     * EC-00001 confirmed (INV-00001) and paid, its mugs shipped, one asked
     * back, received and refunded (CN-00001); EC-00002 waiting to be
     * confirmed, by Nadia; and Sales Lite's own invoice (INV-00002).
     */
    private function trade(): EcommerceOrder
    {
        $first = $this->placed();
        Sanctum::actingAs($this->user);
        $this->postJson(self::ORDERS."/{$first->id}/payments", ['amount' => '28.00', 'payment_date' => self::TODAY])->assertOk();
        $this->ship($first);
        $return = $this->asked($first);
        Sanctum::actingAs($this->user);
        $this->postJson(self::RETURNS."/{$return}/approve")->assertOk();
        $this->postJson(self::RETURNS."/{$return}/receive", ['received_on' => self::TODAY, 'lines' => [['id' => EcommerceReturn::query()->findOrFail($return)->lines->sole()->id, 'condition' => 'resellable']]])->assertOk();
        $mug = SalesDocument::query()->findOrFail($first->refresh()->sales_document_id)->lines->first()->id;
        $this->postJson(self::ORDERS."/{$first->id}/refunds", ['lines' => [['line' => $mug, 'quantity' => 1, 'unit_price' => '8.00']], 'reason' => 'Chipped.', 'back' => 'method', 'return_id' => $return])->assertOk();

        $this->asCustomer(null);
        $cart = $this->cartWith(['tea-towel' => 1]);
        $this->withHeaders(['X-Cart-Token' => $cart])->postJson(self::STORE.'/checkout', $this->order('8.00', [
            'customer' => ['name' => 'Nadia Islam', 'email' => 'nadia@example.test', 'phone' => '+8801700000002'], 'payment_method_id' => $this->ids['Cash on Delivery'],
        ]))->assertCreated();
        $this->flushHeaders();
        Sanctum::actingAs($this->user);

        $contact = $this->business->contacts()->create(['contact_type' => 'business', 'role' => 'customer', 'name' => 'Rahman Traders']);
        $invoice = $this->postJson('/api/v1/sales/invoices', [
            'contact_id' => $contact->id, 'location_id' => $first->location_id, 'document_date' => self::TODAY, 'currency' => 'USD', 'lines' => [['name' => 'Gift wrapping', 'quantity' => '1', 'unit_price' => '5.00']],
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/sales/invoices/{$invoice}/issue")->assertOk();

        return $first->refresh();
    }

    private function numbers(string $query = ''): array
    {
        return collect($this->getJson(self::DOCUMENTS.($query ? "?{$query}" : ''))->assertOk()->json('data'))->pluck('number')->sort()->values()->all();
    }

    public function test_an_order_is_a_document_of_its_own_and_its_invoice_and_credit_note_say_it(): void
    {
        $first = $this->trade();
        $rows  = collect($this->getJson(self::DOCUMENTS)->assertOk()->json('data'))->keyBy(fn (array $row) => "{$row['kind']} {$row['number']}");
        $keys  = array_flip(['kind', 'number', 'revision', 'document_date', 'contact', 'source', 'pos', 'reference', 'status', 'payment_status', 'overdue', 'grand_total', 'currency', 'balance_due', 'location', 'actions', 'delivery']);

        $this->assertSame([
            'kind' => 'ecommerce-orders', 'number' => 'EC-00001', 'revision' => 0, 'document_date' => self::TODAY, 'contact' => 'Karim Rahman', 'source' => 'eCommerce', 'pos' => null,
            'reference' => 'Rahman Shop', 'status' => $first->status, 'payment_status' => 'partially_refunded', 'overdue' => false, 'grand_total' => '28.00', 'currency' => 'USD',
            'balance_due' => null, 'location' => 'Dhaka', 'actions' => [], 'delivery' => [],
        ], array_intersect_key($rows['ecommerce-orders EC-00001'], $keys));
        $this->assertSame(['pending', 'unpaid', 'Nadia Islam'], [$rows['ecommerce-orders EC-00002']['status'], $rows['ecommerce-orders EC-00002']['payment_status'], $rows['ecommerce-orders EC-00002']['contact']]);

        // Its invoice and its refund's credit note: eCommerce's, saying the order - and the return refunded.
        $this->assertSame(['eCommerce', null, 'EC-00001 · Rahman Shop'], [$rows['invoices INV-00001']['source'], $rows['invoices INV-00001']['pos'], $rows['invoices INV-00001']['reference']]);
        $this->assertSame(['eCommerce', 'RMA-00001 · EC-00001 · Rahman Shop'], [$rows['credit-notes CN-00001']['source'], $rows['credit-notes CN-00001']['reference']]);
        $this->assertSame(['Sales Lite', null], [$rows['invoices INV-00002']['source'], $rows['invoices INV-00002']['reference']]);
        // And, from Phase J2b, the return and the packing slip - and J2c, the refund's receipt.
        $this->assertCount(8, $rows);
    }

    public function test_the_ecommerce_source_lists_its_documents_and_the_filters_find_its_orders(): void
    {
        $this->trade();

        $all = ['CN-00001', 'EC-00001', 'EC-00001/1', 'EC-00002', 'INV-00001', 'RF-00001', 'RMA-00001'];

        $this->assertSame($all, $this->numbers('source=ecommerce'));
        $this->assertSame(['CN-00001', 'INV-00001', 'INV-00002'], $this->numbers('source=sales'));
        $this->assertSame([], $this->numbers('source=pos'));

        // An order by its number - its invoice by its reference, its return and packing slip by their order - its customer or e-mail.
        $this->assertSame(array_values(array_diff($all, ['CN-00001', 'EC-00002'])), array_values(array_diff($this->numbers('search=EC-00001'), ['CN-00001'])));
        $this->assertSame(['EC-00002'], $this->numbers('search=Nadia'));
        $this->assertSame(['EC-00002'], $this->numbers('search=nadia@example'));
        // A type, status or payment of the sales documents' own leaves the orders out; a day without them, too.
        $this->assertSame(['INV-00001', 'INV-00002'], $this->numbers('type=invoice'));
        $this->assertNotContains('EC-00002', $this->numbers('status=issued'));
        $this->assertSame([], $this->numbers('date_from=2026-11-30'));
        $this->assertSame($all, $this->numbers('source=ecommerce&date_from='.self::TODAY.'&date_to='.self::TODAY));
        $this->assertSame([], $this->numbers('source=ecommerce&currency=EUR'));

        // The list as CSV.
        $csv = $this->get(self::DOCUMENTS.'/export?source=ecommerce')->assertOk()->streamedContent();
        $this->assertStringContainsString(self::TODAY.',EC-00002,"eCommerce Order","Nadia Islam",eCommerce,Pending,Unpaid,8.00,USD,,Dhaka', $csv);
        $this->assertStringContainsString(self::TODAY.',INV-00001,Invoice,"Karim Rahman",eCommerce,Issued,Paid,28.00,USD,0.00,Dhaka', $csv);
        $this->assertStringContainsString(self::TODAY.',RMA-00001,Return,"Karim Rahman",eCommerce,Completed,,,USD,,Dhaka', $csv);
        $this->assertStringContainsString(self::TODAY.',EC-00001/1,"Packing Slip","Karim Rahman",eCommerce,Shipped,,,USD,,Dhaka', $csv);
        $this->assertStringContainsString(self::TODAY.',RF-00001,"Refund Receipt","Karim Rahman",eCommerce,Completed,,8.00,USD,,Dhaka', $csv);
    }

    public function test_a_return_a_packing_slip_and_a_refund_receipt_are_rows_of_their_own(): void
    {
        $first = $this->trade();
        $rows  = collect($this->getJson(self::DOCUMENTS.'?source=ecommerce')->assertOk()->json('data'))->keyBy(fn (array $row) => "{$row['kind']} {$row['number']}");
        $keys  = array_flip(['kind', 'number', 'document_date', 'contact', 'source', 'reference', 'status', 'payment_status', 'grand_total', 'currency', 'balance_due', 'location', 'actions', 'order_id']);
        $row   = fn (string $kind, string $number, array $own) => [
            'kind' => $kind, 'number' => $number, 'document_date' => self::TODAY, 'contact' => 'Karim Rahman', 'source' => 'eCommerce', 'payment_status' => null,
            'currency' => 'USD', 'balance_due' => null, 'location' => 'Dhaka', 'actions' => [], 'order_id' => $first->id, 'grand_total' => null, ...$own,
        ];

        $listed = fn (string $key) => collect($rows[$key])->intersectByKeys($keys)->sortKeys()->all();

        // The return, Completed by its refund; the shipment's packing slip, its order's number and its own.
        $this->assertSame(collect($row('ecommerce-returns', 'RMA-00001', ['reference' => 'EC-00001 · Rahman Shop', 'status' => 'completed']))->sortKeys()->all(), $listed('ecommerce-returns RMA-00001'));
        $this->assertSame(collect($row('ecommerce-shipments', 'EC-00001/1', ['reference' => 'Rahman Shop', 'status' => 'shipped']))->sortKeys()->all(), $listed('ecommerce-shipments EC-00001/1'));
        // Phase J2c: the refund paid back by its method - its receipt, what went back.
        $this->assertSame(
            collect($row('ecommerce-refund-receipts', 'RF-00001', ['reference' => 'RMA-00001 · EC-00001 · Rahman Shop', 'status' => 'completed', 'grand_total' => '8.00']))->sortKeys()->all(),
            $listed('ecommerce-refund-receipts RF-00001'),
        );

        // Each by its own number; a shipment by its tracking number too.
        $this->assertSame(['RMA-00001'], $this->numbers('search=RMA-00001'));
        $this->assertSame(['RF-00001'], $this->numbers('search=RF-00001'));
        EcommerceFulfilment::query()->sole()->update(['tracking_number' => 'PTH-7781']);
        $this->assertSame(['EC-00001/1'], $this->numbers('search=PTH-7781'));
        $this->assertSame('Rahman Shop · PTH-7781', collect($this->getJson(self::DOCUMENTS.'?search=PTH-7781')->json('data'))->sole()['reference']);
    }

    public function test_orders_are_listed_for_whoever_may_view_them_at_their_locations(): void
    {
        $this->trade();

        // Invoices and credit notes, without View Orders: no order of its own.
        Sanctum::actingAs($this->member(['documents.view', 'sales.invoices.view', 'sales.credit_notes.view']));
        $this->assertSame(['CN-00001', 'INV-00001'], $this->numbers('source=ecommerce'));

        // View Orders without the sales documents: the orders alone, and their returns, packing slips and refund receipts.
        Sanctum::actingAs($this->member(['documents.view', 'ecommerce.orders.view']));
        $this->assertSame(['EC-00001', 'EC-00001/1', 'EC-00002', 'RF-00001', 'RMA-00001'], $this->numbers());

        // Another location: none of them.
        $elsewhere = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Chattogram', 'code' => 'CTG']);
        Sanctum::actingAs($this->member(['documents.view', 'ecommerce.orders.view', 'sales.invoices.view'], [$elsewhere->id]));
        $this->assertSame([], $this->numbers());
    }
}
