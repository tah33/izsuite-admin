<?php

namespace Tests\Feature;

use App\Enums\DocumentType;
use App\Mail\StoreReturnMail;
use App\Models\User\EcommerceOrder;
use App\Models\User\EcommerceOrderEmail;
use App\Models\User\EcommerceReturn;
use App\Models\User\EcommerceReturnLine;
use App\Models\User\SalesDocument;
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
 * A received return completed by a replacement or a repair (Doc 19 section
 * 19.33 - Phase I3), under Process Returns: what came back sent to the
 * customer at no charge on a day from when it came to today, with its
 * carrier and tracking - no refund, no credit note, the order's delivery
 * status as its returns left it - the customer e-mailed and the order's log
 * told; a refunded return is completed by its refund.
 */
class EcommerceReturnReplacementTest extends TestCase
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

    /** The return $id approved and received on $on (today when not given), each product by its title in $conditions, else resellable. */
    private function received(int $id, array $conditions = [], ?string $on = null): void
    {
        Sanctum::actingAs($this->user);
        $this->postJson(self::RETURNS."/{$id}/approve")->assertOk();
        $this->postJson(self::RETURNS."/{$id}/receive", [
            'received_on' => $on ?? now()->toDateString(),
            'lines'       => EcommerceReturn::query()->findOrFail($id)->lines->map(fn (EcommerceReturnLine $line) => ['id' => $line->id, 'condition' => $conditions[$line->title] ?? 'resellable'])->all(),
        ])->assertOk();
    }

    private function sendBack(int $id, array $fields): TestResponse
    {
        Sanctum::actingAs($this->user);

        return $this->postJson(self::RETURNS."/{$id}/send-back", $fields);
    }

    private function memberName(): string
    {
        return trim("{$this->user->first_name} {$this->user->last_name}");
    }

    public function test_a_received_return_is_completed_by_a_replacement_sent_with_its_tracking_at_no_charge(): void
    {
        $order = $this->placed();
        $this->ship($order, ['Ceramic Mug' => 2, 'Tea Towel' => 1], '2026-11-30');
        $id    = $this->asked($order, ['resolution' => 'replacement'], ['Ceramic Mug' => 2, 'Tea Towel' => 1]);
        $body  = ['as' => 'replacement', 'sent_on' => '2026-12-11'];

        // Nothing goes back before the return came.
        $this->sendBack($id, $body)->assertUnprocessable()->assertJsonValidationErrors(['status' => 'Receive return RMA-00001 before sending anything back.']);
        $this->postJson(self::RETURNS."/{$id}/approve")->assertOk();
        $this->sendBack($id, $body)->assertJsonValidationErrors(['status' => 'Receive return RMA-00001 before sending anything back.']);
        // The towel never came back.
        $this->postJson(self::RETURNS."/{$id}/receive", [
            'received_on' => '2026-11-30',
            'lines'       => EcommerceReturn::query()->findOrFail($id)->lines->map(fn (EcommerceReturnLine $line) => ['id' => $line->id, 'condition' => $line->title === 'Tea Towel' ? 'not_returned' : 'damaged'])->all(),
        ])->assertOk();
        $before = [$order->refresh()->fulfilment_status, $order->status, $order->payment_status];
        $this->assertSame(EcommerceOrder::PARTIALLY_RETURNED, $before[0]);

        $this->travelTo('2026-12-12 10:00:00');
        $this->sendBack($id, [])->assertJsonValidationErrors(['as' => 'Say whether a replacement or the repaired products go.', 'sent_on' => 'Give the day it went.']);
        $this->sendBack($id, ['as' => 'refund', 'sent_on' => '2026-12-11'])->assertJsonValidationErrors(['as' => 'Say whether a replacement or the repaired products go.']);
        $this->sendBack($id, [...$body, 'sent_on' => '2026-11-29'])->assertJsonValidationErrors(['sent_on' => 'Give a day from 2026-11-30 to today.']);
        $this->sendBack($id, [...$body, 'sent_on' => '2026-12-13'])->assertJsonValidationErrors(['sent_on' => 'Give a day from 2026-11-30 to today.']);
        $this->sendBack($id, [...$body, 'tracking_url' => 'not a link'])->assertJsonValidationErrors(['tracking_url' => 'Give the tracking link as a web address, starting https://.']);
        $this->sendBack($id, [...$body, 'carrier' => str_repeat('x', 101)])->assertJsonValidationErrors(['carrier' => 'Keep the carrier to 100 characters.']);
        $this->assertSame(EcommerceReturn::RECEIVED, EcommerceReturn::query()->findOrFail($id)->status);

        $sent = ['on' => '2026-12-11', 'carrier' => 'Pathao', 'tracking_number' => 'PTH-123', 'tracking_url' => 'https://track.example.test/PTH-123'];
        $this->sendBack($id, [...$body, 'carrier' => 'Pathao', 'tracking_number' => 'PTH-123', 'tracking_url' => 'https://track.example.test/PTH-123'])->assertOk()
            ->assertJsonPath('message', 'A replacement for return RMA-00001 is on its way: the customer is e-mailed.')
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.completed_as', 'replacement')
            ->assertJsonPath('data.sent', [...$sent, 'by' => $this->memberName()])
            ->assertJsonPath('data.refund', null);

        Mail::assertSent(StoreReturnMail::class, function (StoreReturnMail $mail) {
            if ($mail->mailSubject !== 'Your replacement for return RMA-00001 is on its way') {
                return false;
            }
            $mail->assertSeeInText('We have sent you a replacement for your return RMA-00001 (order EC-00001) on 11 Dec 2026, at no charge. On its way to you:');
            $mail->assertSeeInText('2 × Ceramic Mug');
            // What did not come back is not sent.
            $mail->assertDontSeeInText('Tea Towel');
            $mail->assertSeeInText('Carrier: Pathao');
            $mail->assertSeeInText('Tracking number: PTH-123');
            $mail->assertSeeInText('Track your parcel: https://track.example.test/PTH-123');
            $mail->assertSeeInHtml('href="https://track.example.test/PTH-123"', false);

            // A guest's order: no account page to link to.
            return $mail->return['link'] === null;
        });
        $this->assertDatabaseHas('ecommerce_order_emails', ['ecommerce_order_id' => $order->id, 'kind' => EcommerceOrderEmail::RETURN_REPLACED, 'status' => EcommerceOrderEmail::SENT]);
        $this->assertDatabaseHas('activity_logs', ['model_id' => $order->id, 'description' => 'Sent a replacement for the return RMA-00001 of the order EC-00001']);

        // No money moves, and the order stands as its returns left it.
        $this->assertDatabaseCount('ecommerce_refunds', 0);
        $this->assertSame(0, SalesDocument::query()->where('type', DocumentType::CreditNote->value)->count());
        $order->refresh();
        $this->assertSame($before, [$order->fulfilment_status, $order->status, $order->payment_status]);

        // Once - and neither cancelled nor refunded after it: the order itself may be.
        $this->sendBack($id, $body)->assertJsonValidationErrors(['status' => 'Return RMA-00001 was completed already.']);
        $this->postJson(self::RETURNS."/{$id}/cancel", ['reason' => 'No.'])->assertJsonValidationErrors(['status' => 'Return RMA-00001 was completed already.']);
        $this->getJson(self::ORDERS."/{$order->id}/refund?return_id={$id}")->assertStatus(409)
            ->assertJsonPath('message', 'Return RMA-00001 was completed by a replacement: refund the order itself if something is owed.');
        $this->getJson(self::ORDERS."/{$order->id}/refund")->assertOk();

        $this->getJson(self::RETURNS."/{$id}")->assertJsonPath('data.completed_as', 'replacement')->assertJsonPath('data.sent.by', $this->memberName())->assertJsonPath('data.received_on', '2026-11-30');
        $this->getJson(self::RETURNS.'?status=completed')->assertJsonCount(1, 'data');
        $this->getJson(self::ORDERS."/{$order->id}")->assertJsonPath('data.returns.0.status', 'completed');

        // The customer's page: how it was completed, and its tracking; the towel that never came may be asked for again.
        $this->page()->assertJsonPath('data.fulfilment_status', 'partially_returned')
            ->assertJsonPath('data.returns.0.status', 'completed')
            ->assertJsonPath('data.returns.0.completed_as', 'replacement')
            ->assertJsonPath('data.returns.0.sent', $sent)
            ->assertJsonPath('data.returns.0.lines', [['title' => 'Ceramic Mug', 'quantity' => 2, 'missing' => false], ['title' => 'Tea Towel', 'quantity' => 1, 'missing' => true]])
            ->assertJsonPath('data.returnable', [['line' => $this->line($order, 'Tea Towel')->id, 'title' => 'Tea Towel', 'options' => [], 'left' => 1, 'until' => '2026-12-30']]);
    }

    public function test_a_repair_goes_back_without_tracking_and_a_refunded_return_is_completed_by_its_refund(): void
    {
        $token = $this->verifiedCustomer();
        $order = $this->placed($token);
        $this->ship($order);
        $first = $this->asked($order, ['reason' => 'defective', 'resolution' => 'repair']);
        $this->received($first, ['Ceramic Mug' => 'defective']);
        $before = $order->refresh()->fulfilment_status;

        $this->sendBack($first, ['as' => 'repair', 'sent_on' => self::TODAY, 'carrier' => '', 'tracking_number' => null])->assertOk()
            ->assertJsonPath('message', 'The repaired products of return RMA-00001 are on their way: the customer is e-mailed.')
            ->assertJsonPath('data.completed_as', 'repair')
            ->assertJsonPath('data.sent', ['on' => self::TODAY, 'carrier' => null, 'tracking_number' => null, 'tracking_url' => null, 'by' => $this->memberName()]);
        Mail::assertSent(StoreReturnMail::class, function (StoreReturnMail $mail) use ($order) {
            if ($mail->mailSubject !== 'Your repaired products from return RMA-00001 are on their way') {
                return false;
            }
            $mail->assertSeeInText('We have repaired what you sent back for your return RMA-00001 (order EC-00001) and sent it back to you on 29 Nov 2026, at no charge. On its way to you:');
            $mail->assertSeeInText('1 × Ceramic Mug');
            $mail->assertDontSeeInText('Carrier:');
            $mail->assertDontSeeInText('Tracking number:');
            $mail->assertDontSeeInText('Track your parcel');

            // Their account's page of the order.
            return $mail->return['link'] === rtrim((string) config('app.frontend_url'), '/')."/store/rahman-shop/account/orders/{$order->id}";
        });
        $this->assertDatabaseHas('ecommerce_order_emails', ['ecommerce_order_id' => $order->id, 'kind' => EcommerceOrderEmail::RETURN_REPAIRED, 'status' => EcommerceOrderEmail::SENT]);
        $this->assertDatabaseHas('activity_logs', ['model_id' => $order->id, 'description' => 'Sent the repaired products of the return RMA-00001 of the order EC-00001']);
        $this->assertSame($before, $order->refresh()->fulfilment_status);
        $this->getJson(self::ORDERS."/{$order->id}/refund?return_id={$first}")->assertStatus(409)
            ->assertJsonPath('message', 'Return RMA-00001 was completed by a repair: refund the order itself if something is owed.');

        // The other mug refunded instead: completed by its refund, nothing sent.
        $second = $this->asked($order);
        $this->received($second);
        $mug    = SalesDocument::query()->findOrFail($order->sales_document_id)->lines->values()[0]->id;
        $this->postJson(self::ORDERS."/{$order->id}/refunds", ['lines' => [['line' => $mug, 'quantity' => 1, 'unit_price' => 8]], 'reason' => 'Chipped mug.', 'back' => 'method', 'return_id' => $second])->assertOk();
        $this->getJson(self::RETURNS."/{$second}")->assertJsonPath('data.status', 'completed')->assertJsonPath('data.completed_as', 'refund')->assertJsonPath('data.sent', null);
        $this->sendBack($second, ['as' => 'replacement', 'sent_on' => self::TODAY])->assertJsonValidationErrors(['status' => 'Return RMA-00002 was completed already.']);

        $this->asCustomer($token)->getJson(self::STORE."/account/orders/{$order->id}")
            ->assertJsonPath('data.returns.0.completed_as', 'repair')
            ->assertJsonPath('data.returns.0.sent', ['on' => self::TODAY, 'carrier' => null, 'tracking_number' => null, 'tracking_url' => null])
            ->assertJsonPath('data.returns.1.completed_as', 'refund')
            ->assertJsonPath('data.returns.1.sent', null);
    }

    public function test_a_replacement_or_repair_is_sent_under_process_returns_at_the_members_locations(): void
    {
        $order = $this->placed();
        $this->ship($order);
        $id    = $this->asked($order);
        $this->received($id);
        $body  = ['as' => 'replacement', 'sent_on' => self::TODAY];

        Sanctum::actingAs($this->member(['ecommerce.orders.view']));
        $this->getJson(self::RETURNS."/{$id}")->assertOk();
        $this->postJson(self::RETURNS."/{$id}/send-back", $body)->assertForbidden();

        // At another location: not found.
        $elsewhere = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Chattogram', 'code' => 'CTG']);
        Sanctum::actingAs($this->member(['ecommerce.orders.view', 'ecommerce.returns.process'], [$elsewhere->id]));
        $this->postJson(self::RETURNS."/{$id}/send-back", $body)->assertNotFound();

        $member = $this->member(['ecommerce.orders.view', 'ecommerce.returns.process']);
        Sanctum::actingAs($member);
        $this->postJson(self::RETURNS."/{$id}/send-back", $body)->assertOk()->assertJsonPath('data.sent.by', trim("{$member->first_name} {$member->last_name}"));
        $this->assertSame(EcommerceReturn::BY_REPLACEMENT, EcommerceReturn::query()->findOrFail($id)->completed_as);
    }
}
