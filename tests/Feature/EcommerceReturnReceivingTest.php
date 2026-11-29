<?php

namespace Tests\Feature;

use App\Mail\StoreReturnMail;
use App\Models\User\EcommerceOrder;
use App\Models\User\EcommerceOrderEmail;
use App\Models\User\EcommerceReturn;
use App\Models\User\EcommerceReturnLine;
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
 * A return received or cancelled (Doc 19 section 19.33 - Phase I1b): an
 * approved one received on a day from when it was asked for to today, each
 * product with its condition and a note, its customer e-mailed and the
 * order's delivery status following what came back; one not yet received
 * cancelled by the business with why, or withdrawn by its customer while it
 * waits - either way its products may be asked for again.
 */
class EcommerceReturnReceivingTest extends TestCase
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

    private function approve(int $id): void
    {
        Sanctum::actingAs($this->user);
        $this->postJson(self::RETURNS."/{$id}/approve")->assertOk();
    }

    /** The return $id received today, each of its products by its title with the condition in $conditions - or $fields' lines. */
    private function receive(int $id, array $conditions, array $fields = []): TestResponse
    {
        $lines = EcommerceReturn::query()->findOrFail($id)->lines;
        Sanctum::actingAs($this->user);

        return $this->postJson(self::RETURNS."/{$id}/receive", [
            'received_on' => now()->toDateString(),
            ...$fields,
            'lines'       => $fields['lines'] ?? $lines->map(fn (EcommerceReturnLine $line) => ['id' => $line->id, 'condition' => $conditions[$line->title]])->all(),
        ]);
    }

    private function statusesOf(EcommerceOrder $order): array
    {
        $order->refresh();

        return [$order->fulfilment_status, $order->status];
    }

    private function memberName(): string
    {
        return trim("{$this->user->first_name} {$this->user->last_name}");
    }

    public function test_an_approved_return_is_received_with_each_products_condition_and_the_order_follows_what_came_back(): void
    {
        $order = $this->placed();
        $this->ship($order, ['Ceramic Mug' => 2, 'Tea Towel' => 1], '2026-11-30');
        // The e-book waits for payment.
        $this->assertSame([EcommerceOrder::PARTIALLY_FULFILLED, EcommerceOrder::PROCESSING], $this->statusesOf($order));
        $first = $this->asked($order);
        $mug   = EcommerceReturn::query()->findOrFail($first)->lines->sole()->id;

        $this->receive($first, ['Ceramic Mug' => 'damaged'])->assertUnprocessable()->assertJsonValidationErrors(['status' => 'Approve return RMA-00001 before receiving it.']);
        $this->approve($first);

        $this->postJson(self::RETURNS."/{$first}/receive")->assertJsonValidationErrors(['received_on' => 'Give the day it came.', 'lines' => "Give each product's condition."]);
        $this->receive($first, ['Ceramic Mug' => 'damaged'], ['received_on' => '2026-11-29'])->assertJsonValidationErrors(['received_on' => 'Give a day from 2026-11-30 to today.']);
        $this->receive($first, ['Ceramic Mug' => 'damaged'], ['received_on' => '2026-12-01'])->assertJsonValidationErrors(['received_on' => 'Give a day from 2026-11-30 to today.']);
        $this->receive($first, ['Ceramic Mug' => 'lost'])->assertJsonValidationErrors(['lines.0.condition' => 'Give its condition.']);
        $this->receive($first, [], ['lines' => [['id' => $mug, 'condition' => 'damaged'], ['id' => $mug + 100, 'condition' => 'damaged']]])->assertJsonValidationErrors(['lines' => "Give each product's condition."]);
        $this->receive($first, ['Ceramic Mug' => 'not_returned'])->assertJsonValidationErrors(['lines' => 'Nothing came back? Cancel the return instead, saying why.']);
        $this->assertSame(EcommerceReturn::APPROVED, EcommerceReturn::query()->findOrFail($first)->status);

        $this->receive($first, ['Ceramic Mug' => 'damaged'], ['note' => 'Chipped on the handle.'])->assertOk()
            ->assertJsonPath('message', 'Return RMA-00001 is received: the customer is e-mailed.')
            ->assertJsonPath('data.status', 'received')
            ->assertJsonPath('data.received_on', '2026-11-30')
            ->assertJsonPath('data.received_note', 'Chipped on the handle.')
            ->assertJsonPath('data.received_by', $this->memberName())
            ->assertJsonPath('data.lines', [['id' => $mug, 'title' => 'Ceramic Mug', 'quantity' => 1, 'condition' => 'damaged']]);
        Mail::assertSent(StoreReturnMail::class, function (StoreReturnMail $mail) {
            if ($mail->mailSubject !== 'We have received your return RMA-00001') {
                return false;
            }
            $mail->assertSeeInText('We received what you sent back for your return RMA-00001 (order EC-00001) on 30 Nov 2026. We will be in touch about what you asked for: a refund.');
            $mail->assertSeeInText('1 × Ceramic Mug');
            $mail->assertDontSeeInText('did not reach us');
            // The condition and the note are the business's alone.
            $mail->assertDontSeeInText('Chipped on the handle.');

            return true;
        });
        $this->assertDatabaseHas('ecommerce_order_emails', ['ecommerce_order_id' => $order->id, 'kind' => EcommerceOrderEmail::RETURN_RECEIVED, 'status' => EcommerceOrderEmail::SENT]);
        $this->assertDatabaseHas('activity_logs', ['model_id' => $order->id, 'description' => 'Received the return RMA-00001 of the order EC-00001']);
        $this->assertSame([EcommerceOrder::PARTIALLY_RETURNED, EcommerceOrder::PROCESSING], $this->statusesOf($order));

        // Once - and a received return is not cancelled.
        $this->receive($first, ['Ceramic Mug' => 'damaged'])->assertJsonValidationErrors(['status' => 'Return RMA-00001 was received already.']);
        $this->postJson(self::RETURNS."/{$first}/cancel", ['reason' => 'Changed our mind.'])->assertJsonValidationErrors(['status' => 'Return RMA-00001 was received already.']);
        $this->page()->assertJsonPath('data.fulfilment_status', 'partially_returned')
            ->assertJsonPath('data.returns.0.status', 'received')
            ->assertJsonPath('data.returns.0.received_on', '2026-11-30')
            ->assertJsonPath('data.returns.0.lines', [['title' => 'Ceramic Mug', 'quantity' => 1, 'missing' => false]])
            ->assertJsonPath('data.returnable.0.left', 1)
            ->assertJsonPath('data.returnable.1.left', 1);

        // The rest, but the towel never came: it may be asked for again.
        $second = $this->asked($order, ['reason' => 'unwanted', 'resolution' => 'credit', 'comments' => null], ['Ceramic Mug' => 1, 'Tea Towel' => 1]);
        $this->approve($second);
        $this->receive($second, ['Ceramic Mug' => 'resellable', 'Tea Towel' => 'not_returned'])->assertOk();
        Mail::assertSent(StoreReturnMail::class, function (StoreReturnMail $mail) {
            if ($mail->mailSubject !== 'We have received your return RMA-00002') {
                return false;
            }
            $mail->assertSeeInText('We will be in touch about what you asked for: store credit.');
            $mail->assertSeeInText('1 × Tea Towel - did not reach us');
            $mail->assertDontSeeInText('Ceramic Mug - did not reach us');

            return true;
        });
        $this->assertSame([EcommerceOrder::PARTIALLY_RETURNED, EcommerceOrder::PROCESSING], $this->statusesOf($order));
        $this->page()->assertJsonPath('data.returns.1.lines.1', ['title' => 'Tea Towel', 'quantity' => 1, 'missing' => true])
            ->assertJsonPath('data.returnable', [['line' => $this->line($order, 'Tea Towel')->id, 'title' => 'Tea Towel', 'options' => [], 'left' => 1, 'until' => '2026-12-30']]);

        // Everything that ships back in full: Returned, the status still as it was delivered and paid.
        $third = $this->asked($order, ['reason' => 'unwanted', 'resolution' => 'refund', 'comments' => null], ['Tea Towel' => 1]);
        $this->approve($third);
        $this->receive($third, ['Tea Towel' => 'resellable'])->assertOk();
        $this->assertSame([EcommerceOrder::RETURNED, EcommerceOrder::PROCESSING], $this->statusesOf($order));
        $this->page()->assertJsonPath('data.returnable', []);

        Sanctum::actingAs($this->user);
        $this->getJson(self::RETURNS.'?status=received')->assertJsonCount(3, 'data');
        $this->getJson(self::ORDERS.'?fulfilment_status=returned')->assertJsonCount(1, 'data');
        $this->getJson(self::ORDERS."/{$order->id}")->assertJsonPath('data.fulfilment_status', 'returned')->assertJsonPath('data.returns.2.status', 'received');
    }

    public function test_a_return_not_yet_received_is_cancelled_with_why_and_its_products_may_be_asked_for_again(): void
    {
        $order = $this->placed();
        $this->ship($order);
        $first = $this->asked($order, [], ['Ceramic Mug' => 2]);
        $this->page()->assertJsonPath('data.returnable', []);

        Sanctum::actingAs($this->user);
        $this->postJson(self::RETURNS."/{$first}/cancel")->assertJsonValidationErrors(['reason' => 'Say why: the customer is shown it.']);
        $this->postJson(self::RETURNS."/{$first}/cancel", ['reason' => "You wrote that the mugs are fine after all.\nThank you."])->assertOk()
            ->assertJsonPath('message', 'Return RMA-00001 is cancelled: the customer is e-mailed why.')
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.cancel_reason', "You wrote that the mugs are fine after all.\nThank you.")
            ->assertJsonPath('data.cancelled_at', '2026-11-29T10:00:00+00:00')
            ->assertJsonPath('data.cancelled_by', $this->memberName())
            ->assertJsonPath('data.withdrawn', false);
        $this->postJson(self::RETURNS."/{$first}/cancel", ['reason' => 'Again.'])->assertJsonValidationErrors(['status' => 'Return RMA-00001 was cancelled already.']);
        $this->postJson(self::RETURNS."/{$first}/approve")->assertJsonValidationErrors(['status' => 'Return RMA-00001 was cancelled already.']);

        Mail::assertSent(StoreReturnMail::class, function (StoreReturnMail $mail) {
            if ($mail->mailSubject !== 'Your return RMA-00001 is cancelled') {
                return false;
            }
            $mail->assertSeeInText('We have cancelled your return RMA-00001 for your order EC-00001.');
            $mail->assertSeeInText('You wrote that the mugs are fine after all.');
            $mail->assertSeeInText('2 × Ceramic Mug');

            return true;
        });
        $this->assertDatabaseHas('ecommerce_order_emails', ['ecommerce_order_id' => $order->id, 'kind' => EcommerceOrderEmail::RETURN_CANCELLED, 'status' => EcommerceOrderEmail::SENT]);
        $this->assertDatabaseHas('activity_logs', ['model_id' => $order->id, 'description' => 'Cancelled the return RMA-00001 of the order EC-00001']);

        // Its mugs offered again, the customer shown why.
        $this->page()->assertJsonPath('data.returnable.0.left', 2)
            ->assertJsonPath('data.returns.0.status', 'cancelled')
            ->assertJsonPath('data.returns.0.cancellation', "You wrote that the mugs are fine after all.\nThank you.")
            ->assertJsonPath('data.returns.0.withdrawn', false);

        // Approved, it may still be cancelled; rejected, it may not.
        $second = $this->asked($order);
        $this->approve($second);
        $this->postJson(self::RETURNS."/{$second}/cancel", ['reason' => 'Nothing came in two weeks.'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $third = $this->asked($order);
        Sanctum::actingAs($this->user);
        $this->postJson(self::RETURNS."/{$third}/reject", ['reason' => 'We do not take back opened mugs.'])->assertOk();
        $this->postJson(self::RETURNS."/{$third}/cancel", ['reason' => 'Tidying up.'])->assertJsonValidationErrors(['status' => 'Return RMA-00003 was rejected already.']);

        $this->getJson(self::RETURNS.'?status=cancelled')->assertJsonCount(2, 'data');
        $this->getJson(self::RETURNS."/{$second}")->assertJsonPath('data.decided_by', $this->memberName())->assertJsonPath('data.cancel_reason', 'Nothing came in two weeks.');
        $this->assertSame([EcommerceOrder::PARTIALLY_FULFILLED, EcommerceOrder::PROCESSING], $this->statusesOf($order));
    }

    public function test_the_customer_withdraws_a_request_still_waiting_from_the_orders_page(): void
    {
        $order    = $this->placed();
        $this->ship($order);
        $id       = $this->asked($order, [], ['Ceramic Mug' => 2]);
        $withdraw = fn (string $number): TestResponse => $this->asCustomer(null)->postJson(self::STORE."/orders/{$this->key}/returns/{$number}/withdraw");

        $withdraw('RMA-00009')->assertNotFound();
        $this->asCustomer(null)->postJson(self::STORE.'/orders/'.str_repeat('a', 64).'/returns/RMA-00001/withdraw')->assertNotFound();
        // Answered with the return as it stands and what may be asked for now - its mugs again.
        $withdraw('RMA-00001')->assertOk()
            ->assertJsonPath('message', 'You withdrew your return request RMA-00001.')
            ->assertJsonPath('data.return.status', 'cancelled')
            ->assertJsonPath('data.return.cancellation', null)
            ->assertJsonPath('data.return.withdrawn', true)
            ->assertJsonPath('data.returnable', [['line' => $this->line($order, 'Ceramic Mug')->id, 'title' => 'Ceramic Mug', 'options' => [], 'left' => 2, 'until' => '2026-12-29']]);
        $withdraw('RMA-00001')->assertUnprocessable()->assertJsonValidationErrors(['return' => 'RMA-00001 is cancelled already.']);

        Mail::assertSent(StoreReturnMail::class, function (StoreReturnMail $mail) {
            if ($mail->mailSubject !== 'You withdrew your return request RMA-00001') {
                return false;
            }
            $mail->assertSeeInText('You withdrew your return request RMA-00001 for your order EC-00001: we will not expect anything back.');

            return $mail->return['link'] === rtrim((string) config('app.frontend_url'), '/')."/store/rahman-shop/orders/{$this->key}";
        });
        $this->assertDatabaseHas('ecommerce_order_emails', ['ecommerce_order_id' => $order->id, 'kind' => EcommerceOrderEmail::RETURN_CANCELLED, 'status' => EcommerceOrderEmail::SENT]);
        $this->assertDatabaseHas('activity_logs', ['model_id' => $order->id, 'description' => 'Karim Rahman withdrew the return request RMA-00001 of the order EC-00001']);
        $this->page()->assertJsonPath('data.returnable.0.left', 2)->assertJsonPath('data.returns.0.withdrawn', true);

        // The business sees it withdrawn - by no one of theirs.
        Sanctum::actingAs($this->user);
        $this->getJson(self::RETURNS."/{$id}")->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.withdrawn', true)
            ->assertJsonPath('data.cancelled_by', null)->assertJsonPath('data.cancel_reason', null);

        // Answered, it is no longer the customer's to withdraw.
        $second = $this->asked($order);
        $this->approve($second);
        $withdraw('RMA-00002')->assertJsonValidationErrors(['return' => 'We have answered RMA-00002 already: write to us about it instead.']);
        $this->assertSame(EcommerceReturn::APPROVED, EcommerceReturn::query()->findOrFail($second)->status);
    }

    public function test_a_signed_in_customer_withdraws_from_their_account_and_no_one_else_may(): void
    {
        $token = $this->verifiedCustomer();
        $order = $this->placed($token);
        $this->ship($order);
        $this->asCustomer($token)->ask([['line' => $this->line($order, 'Ceramic Mug')->id, 'quantity' => 1]], [], self::STORE."/account/orders/{$order->id}/returns")->assertCreated();
        $path = self::STORE."/account/orders/{$order->id}/returns/RMA-00001/withdraw";

        $this->asCustomer($this->verifiedCustomer('nadia@example.test', 'Nadia Islam'))->postJson($path)->assertNotFound();
        $this->asCustomer(null)->postJson($path)->assertUnauthorized();
        $this->asCustomer($token)->postJson($path)->assertOk()->assertJsonPath('data.return.withdrawn', true)->assertJsonPath('data.returnable.0.left', 2);

        Mail::assertSent(StoreReturnMail::class, fn (StoreReturnMail $mail) => $mail->mailSubject === 'You withdrew your return request RMA-00001'
            && $mail->return['link'] === rtrim((string) config('app.frontend_url'), '/')."/store/rahman-shop/account/orders/{$order->id}");
        $this->asCustomer($token)->getJson(self::STORE."/account/orders/{$order->id}")->assertJsonPath('data.returns.0.status', 'cancelled')->assertJsonPath('data.returnable.0.left', 2);
    }

    public function test_returns_are_received_and_cancelled_under_process_returns_at_the_members_locations(): void
    {
        $order = $this->placed();
        $this->ship($order);
        $id = $this->asked($order);
        $this->approve($id);
        $body = ['received_on' => self::TODAY, 'lines' => [['id' => EcommerceReturn::query()->findOrFail($id)->lines->sole()->id, 'condition' => 'resellable']]];

        Sanctum::actingAs($this->member(['ecommerce.orders.view']));
        $this->getJson(self::RETURNS."/{$id}")->assertOk();
        $this->postJson(self::RETURNS."/{$id}/receive", $body)->assertForbidden();
        $this->postJson(self::RETURNS."/{$id}/cancel", ['reason' => 'No.'])->assertForbidden();

        // At another location: not found.
        $elsewhere = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Chattogram', 'code' => 'CTG']);
        Sanctum::actingAs($this->member(['ecommerce.orders.view', 'ecommerce.returns.process'], [$elsewhere->id]));
        $this->postJson(self::RETURNS."/{$id}/receive", $body)->assertNotFound();
        $this->postJson(self::RETURNS."/{$id}/cancel", ['reason' => 'No.'])->assertNotFound();

        Sanctum::actingAs($this->member(['ecommerce.orders.view', 'ecommerce.returns.process']));
        $this->postJson(self::RETURNS."/{$id}/receive", $body)->assertOk()->assertJsonPath('data.lines.0.condition', 'resellable');
        $this->assertSame(EcommerceOrder::PARTIALLY_RETURNED, $order->refresh()->fulfilment_status);
    }
}
