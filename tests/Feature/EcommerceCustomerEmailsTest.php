<?php

namespace Tests\Feature;

use App\Mail\StoreOrderMail;
use App\Mail\StoreRefundMail;
use App\Mail\StoreReturnMail;
use App\Models\Shared\ActivityLog;
use App\Models\User\EcommerceOrder;
use App\Models\User\EcommerceOrderEmail;
use App\Models\User\EcommerceSetting;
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
 * The customer's notifications (Doc 19 sections 19.35 and 19.37 - Phase I5):
 * Settings → eCommerce's customer e-mails - each kind of an order's e-mail,
 * the optional ones the business may stop, and its own words shown in each -
 * an e-mail stopped neither sent nor kept, and the e-mails sent about a
 * customer's orders listed on their account.
 */
class EcommerceCustomerEmailsTest extends TestCase
{
    use AsksForReturns;
    use ChecksOutAStore;
    use OffersSalesLite;
    use RefreshDatabase;
    use RunsAStorefront;
    use SignsInStoreCustomers;
    use SignsIntoBusinesses;

    private const EMAILS = '/api/v1/business-settings/ecommerce/customer-emails';

    protected function setUp(): void
    {
        parent::setUp();

        $this->openReturnsStore();
    }

    private function saveEmails(array $emails): TestResponse
    {
        Sanctum::actingAs($this->user);

        return $this->putJson(self::EMAILS, ['emails' => $emails]);
    }

    /** The kinds of $order's e-mails, as they were kept. */
    private function kept(EcommerceOrder $order): array
    {
        return $order->emails()->orderBy('id')->pluck('kind')->all();
    }

    public function test_the_customer_emails_are_listed_saved_with_their_words_and_logged(): void
    {
        $this->getJson(self::EMAILS)->assertOk()
            ->assertJsonCount(20, 'data')
            ->assertJsonPath('data.0', ['kind' => 'order_received', 'optional' => false, 'send' => true, 'words' => null])
            ->assertJsonPath('data.1', ['kind' => 'order_confirmed', 'optional' => true, 'send' => true, 'words' => null])
            // Doc 21 Phase H2j: a gift card's code always goes.
            ->assertJsonPath('data.10', ['kind' => 'gift_cards_delivered', 'optional' => false, 'send' => true, 'words' => null])
            ->assertJsonPath('data.19.kind', 'refund_completed');

        // An e-mail the customer needs always goes.
        $this->saveEmails([['kind' => 'order_received', 'send' => true], ['kind' => 'payment_failed', 'send' => false]])
            ->assertUnprocessable()->assertJsonValidationErrors(['emails.1.send' => 'This e-mail always goes: your customer needs it.']);
        $this->saveEmails([['kind' => 'order_received', 'send' => true, 'words' => str_repeat('a', 1001)]])->assertJsonValidationErrors(['emails.0.words' => 'Keep your words to 1000 characters.']);
        $this->saveEmails([['kind' => 'order_lost', 'send' => true]])->assertJsonValidationErrors('emails.0.kind');
        $this->saveEmails([['kind' => 'order_shipped', 'send' => true], ['kind' => 'order_shipped', 'send' => false]])->assertJsonValidationErrors('emails.0.kind');

        $this->saveEmails([
            ['kind' => 'order_received', 'send' => true, 'words' => "  Thank you for choosing Rahman Shop!\nFree delivery on your next order.  "],
            ['kind' => 'order_shipped', 'send' => false, 'words' => ''],
            ['kind' => 'service_performed', 'send' => false, 'words' => 'Rate us online.'],
        ])->assertOk()
            ->assertJsonPath('message', 'Customer e-mails saved.')
            ->assertJsonPath('data.0.words', "Thank you for choosing Rahman Shop!\nFree delivery on your next order.")
            ->assertJsonPath('data.6', ['kind' => 'order_shipped', 'optional' => true, 'send' => false, 'words' => null]);
        $this->assertSame([
            'order_received'    => ['words' => "Thank you for choosing Rahman Shop!\nFree delivery on your next order."],
            'order_shipped'     => ['off' => true],
            'service_performed' => ['off' => true, 'words' => 'Rate us online.'],
        ], EcommerceSetting::query()->sole()->customer_emails);
        $this->assertTrue(ActivityLog::query()->where('description', 'Updated the eCommerce customer e-mails')->exists());

        // Those not sent are kept as they were; one sent again, without words, is as it started.
        $this->saveEmails([['kind' => 'order_shipped', 'send' => true, 'words' => '  ']])->assertOk()->assertJsonPath('data.6.send', true);
        $this->assertSame(['order_received', 'service_performed'], array_keys(EcommerceSetting::query()->sole()->customer_emails));

        // Under Settings → eCommerce's permission.
        Sanctum::actingAs($this->member(['ecommerce.store.view', 'ecommerce.orders.view']));
        $this->getJson(self::EMAILS)->assertForbidden();
        $this->putJson(self::EMAILS, ['emails' => [['kind' => 'order_shipped', 'send' => false]]])->assertForbidden();
    }

    public function test_an_email_stopped_is_neither_sent_nor_kept_and_the_words_show_in_each_kind(): void
    {
        $this->saveEmails([
            ['kind' => 'order_received', 'send' => true, 'words' => "Thank you for choosing Rahman Shop!\nFree delivery on your next order."],
            ['kind' => 'order_confirmed', 'send' => false],
            ['kind' => 'return_requested', 'send' => true, 'words' => 'We look at every return within two days.'],
            ['kind' => 'refund_completed', 'send' => true, 'words' => 'Sorry it did not work out.'],
        ])->assertOk();

        $order = $this->placed();
        Mail::assertSent(StoreOrderMail::class, function (StoreOrderMail $mail) {
            $mail->assertSeeInHtml('Thank you for choosing Rahman Shop!<br>', false);
            $mail->assertSeeInHtml('Free delivery on your next order.');
            $mail->assertSeeInText("Thank you for choosing Rahman Shop!\nFree delivery on your next order.");

            return $mail->order['kind'] === 'order_received';
        });

        // Confirmed - its e-mail stopped: none sent, none kept.
        Mail::assertNotSent(StoreOrderMail::class, fn (StoreOrderMail $mail) => $mail->order['kind'] === 'order_confirmed');
        $this->assertSame(['order_received'], $this->kept($order));

        // Shipped - an e-mail without words has none.
        $this->ship($order);
        Mail::assertSent(StoreOrderMail::class, fn (StoreOrderMail $mail) => $mail->order['kind'] === 'order_shipped' && $mail->order['words'] === null && ! str_contains($mail->render(), 'border-left:3px solid #1d4ed8'));
        $this->assertSame(['order_received', 'order_shipped'], $this->kept($order));

        // A return's and a refund's e-mails too.
        $this->asked($order);
        Mail::assertSent(StoreReturnMail::class, function (StoreReturnMail $mail) {
            $mail->assertSeeInHtml('We look at every return within two days.');
            $mail->assertSeeInText('We look at every return within two days.');

            return true;
        });

        $mug = SalesDocument::query()->findOrFail($order->refresh()->sales_document_id)->lines->first()->id;
        Sanctum::actingAs($this->user);
        $this->postJson(self::ORDERS."/{$order->id}/refunds", ['lines' => [['line' => $mug, 'quantity' => 1, 'unit_price' => '8.00']], 'reason' => 'A goodwill gesture.', 'back' => 'credit'])->assertOk();
        Mail::assertSent(StoreRefundMail::class, function (StoreRefundMail $mail) {
            $mail->assertSeeInHtml('Sorry it did not work out.');
            $mail->assertSeeInText('Sorry it did not work out.');

            return true;
        });
    }

    public function test_the_customers_account_lists_the_emails_sent_about_its_orders(): void
    {
        $karim = $this->verifiedCustomer();
        $nadia = $this->verifiedCustomer('nadia@example.test', 'Nadia Islam');

        $order = $this->placed($karim);
        $this->travel(1)->minutes();
        $this->ship($order);
        // A guest's order, and Nadia's, are not his; one that failed is not listed.
        $this->placed();
        $this->placed($nadia);
        $failed = $order->emails()->create(['kind' => EcommerceOrderEmail::PAYMENT_LINK, 'to' => 'karim@example.test', 'status' => EcommerceOrderEmail::FAILED]);
        $this->assertNotNull($failed->id);

        $this->asCustomer(null)->getJson(self::STORE.'/account/notifications')->assertUnauthorized();
        $this->asCustomer($karim)->getJson(self::STORE.'/account/notifications')->assertOk()
            ->assertExactJson([
                'data'       => [
                    ['kind' => 'order_shipped', 'order' => ['id' => $order->id, 'number' => 'EC-00001'], 'at' => '2026-11-29T10:01:00+00:00'],
                    ['kind' => 'order_confirmed', 'order' => ['id' => $order->id, 'number' => 'EC-00001'], 'at' => '2026-11-29T10:00:00+00:00'],
                    ['kind' => 'order_received', 'order' => ['id' => $order->id, 'number' => 'EC-00001'], 'at' => '2026-11-29T10:00:00+00:00'],
                ],
                'pagination' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 20, 'total' => 3, 'from' => 1, 'to' => 3, 'has_prev_page' => false, 'has_next_page' => false],
            ]);
        $this->asCustomer($nadia)->getJson(self::STORE.'/account/notifications')->assertJsonCount(2, 'data')->assertJsonPath('data.0.order.number', 'EC-00003');
    }
}
