<?php

namespace Tests\Feature;

use App\Mail\StoreReturnMail;
use App\Models\User\EcommerceOrderEmail;
use App\Models\User\EcommerceReturn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\AsksForReturns;
use Tests\Concerns\ChecksOutAStore;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\RunsAStorefront;
use Tests\Concerns\SignsInStoreCustomers;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * A customer's request to return some of an order's products (Doc 19
 * section 19.33 - Phase I1a), from the order's own page or their account's:
 * only products that ship, once sent, within Settings → eCommerce's days from
 * when they reached the customer, never more than was sent less what other
 * returns hold - why, what they would like and their comments; numbered
 * RMA-00001, the customer e-mailed it arrived and the order's log told.
 */
class EcommerceReturnsTest extends TestCase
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

    public function test_a_guest_asks_to_return_what_was_sent_and_is_emailed_it_arrived(): void
    {
        $order = $this->placed();
        $mug   = $this->line($order, 'Ceramic Mug')->id;

        // Nothing sent yet: nothing to return.
        $this->page()->assertOk()->assertJsonPath('data.returnable', [])->assertJsonPath('data.returns', []);
        $this->asCustomer(null)->ask([['line' => $mug, 'quantity' => 1]])->assertUnprocessable()->assertJsonValidationErrors(['lines' => 'Nothing of this order can be returned now.']);

        $this->ship($order);
        $this->page()->assertJsonPath('data.returnable', [['line' => $mug, 'title' => 'Ceramic Mug', 'options' => [], 'left' => 2, 'until' => '2026-12-29']]);

        $this->asCustomer(null)->ask([['line' => $mug, 'quantity' => 3]])->assertUnprocessable()->assertJsonValidationErrors(['lines.0.quantity' => 'Return 2 at most.']);
        $this->asCustomer(null)->ask([['line' => $this->line($order, 'Tea Towel')->id, 'quantity' => 1]])->assertJsonValidationErrors(['lines.0.line' => 'This product cannot be returned now.']);
        $this->asCustomer(null)->ask([['line' => $this->line($order, 'E-Book')->id, 'quantity' => 1]])->assertJsonValidationErrors(['lines.0.line' => 'This product cannot be returned now.']);
        $this->asCustomer(null)->ask([['line' => $mug, 'quantity' => 1]], ['reason' => 'other', 'comments' => ''])->assertJsonValidationErrors(['comments' => 'Tell us more in your comments.']);
        $this->asCustomer(null)->ask([['line' => $mug, 'quantity' => 1], ['line' => $mug, 'quantity' => 1]])->assertJsonValidationErrors(['lines.1.line' => 'Ask for each product once.']);
        $this->assertDatabaseCount('ecommerce_returns', 0);

        $this->asCustomer(null)->ask([['line' => $mug, 'quantity' => 1]])->assertCreated()
            ->assertJsonPath('message', 'Your return request RMA-00001 is sent: we will let you know by e-mail once we have looked at it.')
            ->assertJsonPath('data', [
                'number' => 'RMA-00001', 'status' => 'requested', 'requested_at' => '2026-11-29T10:00:00+00:00', 'lines' => [['title' => 'Ceramic Mug', 'quantity' => 1, 'missing' => false]],
                'reason' => 'damaged', 'resolution' => 'refund', 'comments' => 'One arrived chipped.', 'instructions' => null, 'rejection' => null,
                // Phase I1b.
                'received_on' => null, 'cancellation' => null, 'withdrawn' => false,
                // Phase I3.
                'completed_as' => null, 'sent' => null,
            ]);

        Mail::assertSent(StoreReturnMail::class, function (StoreReturnMail $mail) {
            $mail->assertSeeInText('We have your request to return products from your order EC-00001. Its number is RMA-00001');
            $mail->assertSeeInText('1 × Ceramic Mug');
            $mail->assertSeeInText('Why: Damaged');
            $mail->assertSeeInText('You would like: A refund');
            $mail->assertSeeInHtml('One arrived chipped.');

            // To the e-mail as it was typed, as the order's other e-mails go.
            return $mail->hasTo('Karim@Example.test') && $mail->hasReplyTo('help@rahman.test') && $mail->mailSubject === 'We have your return request RMA-00001 for order EC-00001'
                && $mail->return['link'] === rtrim((string) config('app.frontend_url'), '/')."/store/rahman-shop/orders/{$this->key}";
        });
        $this->assertDatabaseHas('ecommerce_order_emails', ['ecommerce_order_id' => $order->id, 'kind' => EcommerceOrderEmail::RETURN_REQUESTED, 'status' => EcommerceOrderEmail::SENT]);
        $this->assertDatabaseHas('activity_logs', ['model_id' => $order->id, 'description' => 'Karim Rahman asked to return products of the order EC-00001: RMA-00001']);

        // On its page, and one mug left to return: never more than was sent.
        $this->page()->assertJsonPath('data.returns.0.number', 'RMA-00001')->assertJsonPath('data.returnable.0.left', 1);
        $this->asCustomer(null)->ask([['line' => $mug, 'quantity' => 2]])->assertJsonValidationErrors(['lines.0.quantity' => 'Return 1 at most.']);
        $this->asCustomer(null)->ask([['line' => $mug, 'quantity' => 1]], ['reason' => 'unwanted', 'resolution' => 'credit', 'comments' => null])->assertCreated()->assertJsonPath('data.number', 'RMA-00002');
        $this->page()->assertJsonPath('data.returnable', []);
    }

    public function test_the_days_count_from_when_they_reached_the_customer_and_settings_may_take_none(): void
    {
        $order = $this->placed();
        $mug   = $this->line($order, 'Ceramic Mug')->id;
        $this->ship($order, ['Ceramic Mug' => 2, 'Tea Towel' => 1], '2026-12-02');

        // Delivered on 2 December: until 1 January.
        $this->travelTo('2027-01-01 18:00:00');
        $this->page()->assertJsonPath('data.returnable.0', ['line' => $mug, 'title' => 'Ceramic Mug', 'options' => [], 'left' => 2, 'until' => '2027-01-01'])->assertJsonCount(2, 'data.returnable');
        $this->travelTo('2027-01-02 09:00:00');
        $this->page()->assertJsonPath('data.returnable', []);
        $this->asCustomer(null)->ask([['line' => $mug, 'quantity' => 1]])->assertJsonValidationErrors(['lines' => 'Nothing of this order can be returned now.']);

        // Settings → eCommerce: 60 days - then none online.
        Sanctum::actingAs($this->user);
        $settings = ['guest_checkout' => true, 'verify_customer_email' => true, 'price_display' => 'with_tax', 'order_prefix' => 'EC-'];
        $this->putJson('/api/v1/business-settings/ecommerce', [...$settings, 'return_days' => 0])->assertJsonValidationErrors(['return_days' => 'Take returns for a day at least - or leave it empty to take none online.']);
        $this->putJson('/api/v1/business-settings/ecommerce', [...$settings, 'return_days' => 60])->assertOk()->assertJsonPath('data.return_days', 60);
        $this->page()->assertJsonPath('data.returnable.0.until', '2027-01-31');
        Sanctum::actingAs($this->user);
        $this->putJson('/api/v1/business-settings/ecommerce', [...$settings, 'return_days' => null])->assertOk()->assertJsonPath('data.return_days', null);
        $this->page()->assertJsonPath('data.returnable', []);
    }

    public function test_a_signed_in_customer_asks_from_their_account_and_no_one_else_may(): void
    {
        $token = $this->verifiedCustomer();
        $order = $this->placed($token);
        $this->ship($order);
        $path = self::STORE."/account/orders/{$order->id}/returns";

        $this->asCustomer($token)->getJson(self::STORE."/account/orders/{$order->id}")->assertOk()->assertJsonPath('data.returnable.0.left', 2);
        $this->asCustomer($token)->ask([['line' => $this->line($order, 'Ceramic Mug')->id, 'quantity' => 2]], ['resolution' => 'replacement'], $path)->assertCreated();

        $return = EcommerceReturn::sole();
        $this->assertSame([$order->id, $order->storefront_customer_id, 'replacement', '2.000'], [$return->ecommerce_order_id, $return->storefront_customer_id, $return->resolution, (string) $return->lines->sole()->quantity]);
        Mail::assertSent(StoreReturnMail::class, fn (StoreReturnMail $mail) => $mail->return['link'] === rtrim((string) config('app.frontend_url'), '/')."/store/rahman-shop/account/orders/{$order->id}");

        // Another account, or none: not theirs to ask.
        $other = $this->verifiedCustomer('nadia@example.test', 'Nadia Islam');
        $this->asCustomer($other)->ask([['line' => $this->line($order, 'Ceramic Mug')->id, 'quantity' => 1]], [], $path)->assertNotFound();
        $this->asCustomer(null)->ask([['line' => $this->line($order, 'Ceramic Mug')->id, 'quantity' => 1]], [], $path)->assertUnauthorized();
        $this->asCustomer(null)->ask([['line' => 1, 'quantity' => 1]], [], self::STORE.'/orders/'.str_repeat('a', 64).'/returns')->assertNotFound();
        $this->assertDatabaseCount('ecommerce_returns', 1);
    }

    public function test_the_returns_page_lists_them_and_each_is_approved_or_rejected_once(): void
    {
        $order = $this->placed();
        $this->ship($order);
        $first = $this->asked($order);
        $this->travelTo(self::TODAY.' 11:00:00');
        $second = $this->asked($order, ['reason' => 'unwanted', 'resolution' => 'credit', 'comments' => null]);

        Sanctum::actingAs($this->user);
        $this->getJson(self::RETURNS)->assertOk()->assertJsonPath('data.1', [
            'id' => $first, 'number' => 'RMA-00001', 'requested_at' => '2026-11-29T10:00:00+00:00', 'status' => 'requested', 'storefront' => 'Rahman Shop',
            'order' => ['id' => $order->id, 'number' => 'EC-00001'], 'customer' => ['name' => 'Karim Rahman', 'email' => 'karim@example.test'],
            'lines' => [['title' => 'Ceramic Mug', 'quantity' => 1]], 'reason' => 'damaged', 'resolution' => 'refund',
        ])->assertJsonPath('data.0.number', 'RMA-00002')->assertJsonPath('pagination.total', 2);
        $this->getJson(self::RETURNS.'?search=EC-00001')->assertJsonCount(2, 'data');
        $this->getJson(self::RETURNS.'?search=RMA-00002')->assertJsonCount(1, 'data');
        $this->getJson(self::RETURNS.'?search=karim')->assertJsonCount(2, 'data');
        $this->getJson(self::RETURNS.'?search=nadia')->assertJsonCount(0, 'data');
        $this->getJson(self::RETURNS.'?status=approved')->assertJsonCount(0, 'data');
        $this->getJson(self::RETURNS.'?status=lost')->assertJsonValidationErrors('status');
        $this->getJson(self::RETURNS."/{$first}")->assertOk()
            ->assertJsonPath('data.comments', 'One arrived chipped.')->assertJsonPath('data.customer.account', false)->assertJsonPath('data.decided_by', null);

        // Approved with instructions - once.
        $this->postJson(self::RETURNS."/{$first}/approve", ['instructions' => "Post it to House 12, Road 5, Dhaka.\nKeep the box."])->assertOk()
            ->assertJsonPath('message', 'Return RMA-00001 is approved: the customer is e-mailed.')
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.decided_by', trim("{$this->user->first_name} {$this->user->last_name}"));
        $this->postJson(self::RETURNS."/{$first}/reject", ['reason' => 'Too late.'])->assertUnprocessable()->assertJsonValidationErrors(['status' => 'Return RMA-00001 was approved already.']);
        Mail::assertSent(StoreReturnMail::class, fn (StoreReturnMail $mail) => $mail->mailSubject === 'Your return RMA-00001 is approved' && str_contains($mail->render(), 'Keep the box.'));
        $this->assertDatabaseHas('activity_logs', ['model_id' => $order->id, 'description' => 'Approved the return RMA-00001 of the order EC-00001']);

        // Rejected with its reason: what it held may be asked for again.
        $this->postJson(self::RETURNS."/{$second}/reject")->assertJsonValidationErrors(['reason' => 'Say why: the customer is shown it.']);
        $this->postJson(self::RETURNS."/{$second}/reject", ['reason' => 'We do not take back opened mugs.'])->assertOk()
            ->assertJsonPath('message', 'Return RMA-00002 is rejected: the customer is e-mailed why.')
            ->assertJsonPath('data.rejection_reason', 'We do not take back opened mugs.');
        Mail::assertSent(StoreReturnMail::class, fn (StoreReturnMail $mail) => $mail->mailSubject === 'Your return request RMA-00002 was not accepted' && $mail->return['link'] === null
            && str_contains($mail->render(), 'We do not take back opened mugs.'));
        $this->page()->assertJsonPath('data.returnable.0.left', 1)
            ->assertJsonPath('data.returns.0.instructions', "Post it to House 12, Road 5, Dhaka.\nKeep the box.")
            ->assertJsonPath('data.returns.1.status', 'rejected')
            ->assertJsonPath('data.returns.1.rejection', 'We do not take back opened mugs.');

        // The order's page lists them, each to open.
        Sanctum::actingAs($this->user);
        $this->getJson(self::ORDERS."/{$order->id}")->assertJsonPath('data.returns.0', [
            'id' => $first, 'number' => 'RMA-00001', 'status' => 'approved', 'requested_at' => '2026-11-29T10:00:00+00:00', 'lines' => [['title' => 'Ceramic Mug', 'quantity' => 1]],
        ]);
    }

    public function test_returns_are_seen_under_view_orders_and_answered_under_process_returns_at_the_members_locations(): void
    {
        $order = $this->placed();
        $this->ship($order);
        $id = $this->asked($order);

        Sanctum::actingAs($this->member(['ecommerce.orders.view']));
        $this->getJson(self::RETURNS)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson(self::RETURNS."/{$id}")->assertOk();
        $this->postJson(self::RETURNS."/{$id}/approve")->assertForbidden();
        Sanctum::actingAs($this->member(['ecommerce.store.view']));
        $this->getJson(self::RETURNS)->assertForbidden();

        // At another location: none of this order's.
        $elsewhere = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Chattogram', 'code' => 'CTG']);
        Sanctum::actingAs($this->member(['ecommerce.orders.view', 'ecommerce.returns.process'], [$elsewhere->id]));
        $this->getJson(self::RETURNS)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::RETURNS."/{$id}")->assertNotFound();
        $this->postJson(self::RETURNS."/{$id}/approve")->assertNotFound();

        Sanctum::actingAs($this->member(['ecommerce.orders.view', 'ecommerce.returns.process']));
        $this->postJson(self::RETURNS."/{$id}/approve")->assertOk()->assertJsonPath('data.instructions', null);
    }
}
