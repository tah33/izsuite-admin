<?php

namespace Tests\Feature;

use App\Models\User\EcommerceOrder;
use App\Models\User\EcommerceRefund;
use App\Models\User\SalesDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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
 * An online order's refund receipt (Doc 19 section 19.39 - Phase J2c): a
 * refund that paid something back numbered RF-00001 on, by its own sequence,
 * and its receipt a PDF in its invoice's template - what went back, how and
 * why - under View Orders; a refund kept whole as credit has none. Those made
 * before the migration are numbered by it, oldest first.
 */
class EcommerceRefundReceiptsTest extends TestCase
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
        Http::fake(['*/forms/chromium/convert/html' => Http::response('%PDF-1.7 fake', 200, ['Content-Type' => 'application/pdf'])]);
    }

    /** An order paid in full - two mugs, a towel and an e-book, $28 - and a mug of it refunded: back by its method, or kept as credit. */
    private function refunded(string $back = 'method', ?EcommerceOrder $order = null): EcommerceRefund
    {
        $order ??= $this->paid();
        $mug = SalesDocument::query()->findOrFail($order->refresh()->sales_document_id)->lines->first()->id;
        $this->postJson(self::ORDERS."/{$order->id}/refunds", ['lines' => [['line' => $mug, 'quantity' => 1, 'unit_price' => '8.00']], 'reason' => 'Chipped in the box.', 'back' => $back])->assertOk();

        return EcommerceRefund::query()->latest('id')->firstOrFail();
    }

    private function paid(): EcommerceOrder
    {
        $order = $this->placed();
        Sanctum::actingAs($this->user);
        $this->postJson(self::ORDERS."/{$order->id}/payments", ['amount' => '28.00', 'payment_date' => self::TODAY])->assertOk();

        return $order;
    }

    private function receipt(EcommerceRefund $refund, string $query = ''): TestResponse
    {
        return $this->get(self::ORDERS."/{$refund->ecommerce_order_id}/refunds/{$refund->id}/pdf{$query}", ['Accept' => 'application/json']);
    }

    /** The HTML of the last PDF asked of Gotenberg. */
    private function sentHtml(): string
    {
        /** @var Request $request */
        [$request] = Http::recorded()->last();

        return (string) collect($request->data())->firstWhere('filename', 'index.html')['contents'];
    }

    public function test_a_refund_paid_back_is_numbered_and_its_receipt_says_what_went_back(): void
    {
        $refund = $this->refunded();

        $this->assertSame('RF-00001', $refund->number);
        $this->getJson(self::ORDERS."/{$refund->ecommerce_order_id}")->assertOk()->assertJsonPath('data.refunds.0.number', 'RF-00001');

        $this->receipt($refund)->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'inline; filename=Refund-Receipt-RF-00001.pdf');
        $this->receipt($refund, '?download=1')->assertOk()->assertHeader('Content-Disposition', 'attachment; filename=Refund-Receipt-RF-00001.pdf');

        $html = $this->sentHtml();
        $note = SalesDocument::query()->findOrFail($refund->credit_note_id)->number;
        foreach (['Refund Receipt', 'RF-00001', 'Refunded To', 'Karim Rahman', 'Amount Refunded', 'EC-00001', $note, 'Paid Back By', 'Cash on Delivery', 'Chipped in the box.'] as $words) {
            $this->assertStringContainsString($words, $html);
        }
        $this->assertStringNotContainsString('Kept as Credit', $html);

        // The next refund paid back: the next number.
        $this->assertSame('RF-00002', $this->refunded()->number);
    }

    public function test_a_refund_kept_as_credit_has_no_receipt(): void
    {
        $refund = $this->refunded('credit');

        $this->assertNull($refund->number);
        $this->receipt($refund)->assertNotFound()->assertJsonPath('message', 'There is no such refund receipt.');
        // The one after it, paid back, is the first numbered.
        $this->assertSame('RF-00001', $this->refunded()->number);
    }

    public function test_a_receipt_is_seen_by_whoever_may_view_the_order_at_its_location(): void
    {
        $refund = $this->refunded();

        Sanctum::actingAs($this->member(['ecommerce.orders.view']));
        $this->receipt($refund)->assertOk();
        Sanctum::actingAs($this->member(['ecommerce.store.view']));
        $this->receipt($refund)->assertForbidden();
        $elsewhere = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Chattogram', 'code' => 'CTG']);
        Sanctum::actingAs($this->member(['ecommerce.orders.view'], [$elsewhere->id]));
        $this->receipt($refund)->assertNotFound();
        // Another order's refund, asked of this order: none.
        Sanctum::actingAs($this->user);
        $other = $this->placed();
        $this->get(self::ORDERS."/{$other->id}/refunds/{$refund->id}/pdf", ['Accept' => 'application/json'])->assertNotFound();
    }

    public function test_the_migration_numbers_the_refunds_made_before_it(): void
    {
        $first  = $this->refunded();
        $credit = $this->refunded('credit');
        $second = $this->refunded();
        $migration = require database_path('migrations/2025_01_01_000258_add_number_to_ecommerce_refunds.php');

        // Before it: no numbers, no sequence.
        $migration->down();
        $this->assertFalse(DB::table('workspace_sequences')->where('name', EcommerceRefund::NUMBER_SEQUENCE)->exists());
        $migration->up();

        $this->assertSame(['RF-00001', null, 'RF-00002'], [$first->refresh()->number, $credit->refresh()->number, $second->refresh()->number]);
        $this->assertSame(2, DB::table('workspace_sequences')->where('name', EcommerceRefund::NUMBER_SEQUENCE)->value('last_value'));
        $this->assertSame('RF-00003', $this->refunded()->number);
    }
}
