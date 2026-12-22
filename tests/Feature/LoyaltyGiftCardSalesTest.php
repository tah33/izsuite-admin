<?php

namespace Tests\Feature;

use App\Jobs\SendGiftCardEmail;
use App\Mail\RecordMail;
use App\Models\Admin\Currency;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\Shared\IdempotencyKey;
use App\Models\User\LoyaltyGiftCard;
use App\Models\User\PaymentAccount;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use App\Services\Api\Loyalty\LoyaltyGiftCardMailer;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\MakesSalesDocuments;
use Tests\Concerns\OffersLoyalty;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase H2g: gift cards sold (21.27) - an item of the kind Gift Card,
 * only sold, worth its price, with no tax, while Loyalty is on. An invoice
 * paid gives a card for each whole unit of its Gift Card lines - active, in
 * its currency, for its customer, their codes e-mailed - once. Its credit
 * notes take back whole cards, at their price, the latest unused first and a
 * used one never; voiding it takes back all. A programme leaving gift cards
 * out gives no points for them.
 */
class LoyaltyGiftCardSalesTest extends TestCase
{
    use MakesSalesDocuments;
    use OffersLoyalty;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private User $user;

    private Workspace $business;

    private PaymentAccount $cash;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->offerLoyalty();
        Currency::create(['name' => 'US Dollar', 'code' => 'USD', 'symbol' => '$', 'exchange_rate' => 1, 'is_active' => true]);
        // 06:00 in UTC is noon in Dhaka: the business's today is 20 Nov 2026.
        $this->travelTo(Carbon::parse('2026-11-20 06:00:00', 'UTC'));

        $this->user     = $this->signIn(User::factory()->create(['first_name' => 'Nadia', 'last_name' => 'Karim']));
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD'])->save();
        $this->business->businessSetting()->create([
            'user_id' => $this->user->id, 'business_name' => 'Main Business', 'language' => 'en', 'country' => 'BD', 'state' => 'Dhaka', 'email' => 'hello@main.test',
            'city'    => 'Dhaka', 'zip_code' => '1207', 'address_line_1' => 'Road 1', 'timezone' => 'Asia/Dhaka', 'stock_accounting_method' => 'fifo',
        ]);
        $this->setUpSales();
        $this->customer->update(['email' => 'buyer@uddin.test']);
        $this->cash = $this->account();
        $this->postJson('/api/v1/apps/loyalty/activate')->assertOk();
    }

    public function test_a_gift_card_is_only_sold_worth_its_price_with_no_tax_never_in_a_combo_and_made_while_loyalty_is_on(): void
    {
        $gift = $this->giftCard('50.00');
        $this->getJson("/api/v1/items/{$gift}")->assertOk()->assertJsonPath('data.type', 'gift_card');

        $this->postJson('/api/v1/items', $this->giftCardPayload(['usage' => 'both']))->assertUnprocessable()->assertJsonPath('errors.usage.0', 'A gift card can only be sold.');
        $this->postJson('/api/v1/items', $this->giftCardPayload(['sale_price' => null]))->assertUnprocessable()->assertJsonPath('errors.sale_price.0', 'A gift card needs its value as its sales price.');
        $this->postJson('/api/v1/items', $this->giftCardPayload(['sale_price' => '0']))->assertUnprocessable()->assertJsonPath('errors.sale_price.0', 'A gift card needs a value above zero.');
        $this->postJson('/api/v1/items', $this->giftCardPayload(['sale_price' => '10000000.01']))->assertUnprocessable()->assertJsonPath('errors.sale_price.0', 'A gift card holds at most 10,000,000.00.');
        $this->postJson('/api/v1/items', $this->giftCardPayload(['sales_tax_id' => $this->vat->id]))->assertUnprocessable()->assertJsonPath('errors.sales_tax_id.0', 'A gift card takes no tax: tax is charged on what it pays for.');

        // Never a combo's component.
        $this->postJson('/api/v1/items', [
            'type' => 'combo', 'usage' => 'sales', 'name' => 'Gift Set', 'unit' => 'Set', 'combo_pricing' => 'sum', 'combo_display' => 'combo_only',
            'components' => [['item_id' => $this->chair->id, 'quantity' => '1'], ['item_id' => $gift, 'quantity' => '1']],
        ])->assertUnprocessable()->assertJsonPath('errors', ['components.1.item_id' => ['A gift card cannot be part of a combo.']]);

        // What sales documents sold keeps its kind as to gift cards.
        $invoice = $this->issuedInvoice(['document_date' => '2026-11-20', 'lines' => [$this->giftLine($gift, '1', '50.00'), $this->invoice()['lines'][0]]]);
        $this->putJson("/api/v1/items/{$this->chair->id}", $this->giftCardPayload(['name' => 'Office Chair']))->assertUnprocessable()
            ->assertJsonPath('errors.type.0', 'It is on sales documents already, so it cannot become a gift card: add a new item for gift cards.');
        $this->putJson("/api/v1/items/{$gift}", $this->giftCardPayload(['type' => 'service', 'unit' => 'Service']))->assertUnprocessable()
            ->assertJsonPath('errors.type.0', 'It has been sold as a gift card, so it stays one.');
        $this->assertSame([], $this->getJson("/api/v1/sales/invoices/{$invoice}")->assertOk()->json('data.gift_cards_sold'));

        // Loyalty off: none made - one made before may still be changed.
        $this->postJson('/api/v1/apps/loyalty/deactivate')->assertOk();
        $this->postJson('/api/v1/items', $this->giftCardPayload())->assertUnprocessable()->assertJsonPath('errors.type.0', 'Gift cards are sold with the Loyalty app: switch it on first.');
        $this->putJson("/api/v1/items/{$gift}", $this->giftCardPayload(['name' => 'Gift Card Fifty']))->assertOk()->assertJsonPath('data.name', 'Gift Card Fifty');
    }

    public function test_paid_in_full_an_invoice_gives_a_card_for_each_gift_card_once_and_its_customer_has_their_codes_by_e_mail(): void
    {
        Queue::fake();
        $gift    = $this->giftCard('50.00');
        $invoice = $this->issuedInvoice(['document_date' => '2026-11-20', 'lines' => [$this->giftLine($gift, '2', '50.00'), ...array_slice($this->invoice()['lines'], 1)]]);

        // Paid in part: none yet.
        $first = $this->pay($invoice, $this->cash, '60.00', ['payment_date' => '2026-11-20'])->assertCreated()->json('data.id');
        $this->assertSame(0, LoyaltyGiftCard::count());

        // Paid in full: a card for each, active, in its currency, for its customer.
        $this->pay($invoice, $this->cash, '65.00', ['payment_date' => '2026-11-20'])->assertCreated();
        $sold = $this->getJson("/api/v1/sales/invoices/{$invoice}")->assertOk()->json('data.gift_cards_sold');
        $this->assertSame(['GC-00001', 'GC-00002'], array_column($sold, 'number'));
        $this->assertSame(['id' => $sold[0]['id'], 'number' => 'GC-00001', 'last4' => $sold[0]['last4'], 'value' => '50.00', 'balance' => '50.00', 'status' => 'active'], $sold[0]);

        $card = $sold[0]['id'];
        $this->getJson("/api/v1/loyalty/gift-cards/{$card}")->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.currency', 'USD')
            ->assertJsonPath('data.initial_value', '50.00')
            ->assertJsonPath('data.customer', ['id' => $this->customer->id, 'name' => 'Uddin Traders'])
            ->assertJsonPath('data.sale', ['id' => $invoice, 'number' => 'INV-00001', 'taken_back_at' => null])
            ->assertJsonPath('data.created_by', 'Nadia Karim');
        // Its first entry says the sale - never a payment of the invoice.
        $this->getJson("/api/v1/loyalty/gift-cards/{$card}/entries")->assertOk()
            ->assertJsonPath('data.0.type', 'issued')
            ->assertJsonPath('data.0.amount', '50.00')
            ->assertJsonPath('data.0.reason', 'Sold on INV-00001')
            ->assertJsonPath('data.0.invoice', null);
        $this->getJson("/api/v1/sales/invoices/{$invoice}")->assertJsonPath('data.gift_card_amount', '0.00')->assertJsonPath('data.payment_status', 'paid');
        $this->assertTrue(ActivityLog::where('description', 'Issued gift card GC-00001 for $50.00 to Uddin Traders, sold on INV-00001')->exists());

        // Their codes e-mailed, once the payment is saved: the job carries the cards, never a code.
        $ids = array_column($sold, 'id');
        Queue::assertPushed(SendGiftCardEmail::class, fn (SendGiftCardEmail $job) => $job->workspaceId === $this->business->id && $job->cardIds === $ids);
        Mail::fake();
        (new SendGiftCardEmail($this->business->id, $ids))->handle(app(LoyaltyGiftCardMailer::class));
        $codes = array_map(fn (int $id) => LoyaltyGiftCard::written(LoyaltyGiftCard::findOrFail($id)->code), $ids);
        Mail::assertSent(RecordMail::class, fn (RecordMail $mail) => $mail->hasTo('buyer@uddin.test')
            && $mail->mailSubject === 'Your gift cards from Main Business'
            && str_contains($mail->body, "Thank you for buying 2 gift cards on invoice INV-00001. They are ready to use:\n\nGift card GC-00001, worth $50.00\nCode: {$codes[0]}\n\nGift card GC-00002, worth $50.00\nCode: {$codes[1]}"));

        // A payment reversed leaves them; paid again, none more.
        $this->postJson("/api/v1/sales/payments/{$first}/reverse", ['reason' => 'Entered twice'])->assertOk();
        $this->getJson("/api/v1/sales/invoices/{$invoice}")->assertJsonPath('data.payment_status', 'partially_paid')->assertJsonPath('data.gift_cards_sold.1.status', 'active');
        $this->pay($invoice, $this->cash, '60.00', ['payment_date' => '2026-11-20'])->assertCreated();
        $this->assertSame(2, LoyaltyGiftCard::count());
        Queue::assertPushed(SendGiftCardEmail::class, 1);

        // Phase H2h: their values hidden from whoever does not see Sales values.
        $viewer = User::factory()->create(['first_name' => 'Rafi', 'last_name' => 'Ahmed']);
        $role   = $this->business->roles()->create(['name' => 'Invoices only', 'permissions' => ['sales.invoices.view']]);
        $this->business->members()->create(['user_id' => $viewer->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);
        Sanctum::actingAs($viewer);
        $this->getJson("/api/v1/sales/invoices/{$invoice}")->assertOk()
            ->assertJsonPath('data.gift_cards_sold.0', ['id' => $ids[0], 'number' => 'GC-00001', 'last4' => $sold[0]['last4'], 'value' => null, 'balance' => null, 'status' => 'active']);
    }

    public function test_a_credit_note_takes_back_whole_cards_at_their_price_the_latest_unused_first_never_a_used_one_and_voided_gives_new_ones(): void
    {
        $gift    = $this->giftCard('50.00');
        $invoice = $this->issuedInvoice(['document_date' => '2026-11-20', 'lines' => [$this->giftLine($gift, '3', '50.00')]]);
        $line    = $this->lineOf($invoice, 0);
        $this->pay($invoice, $this->cash, '150.00', ['payment_date' => '2026-11-20'])->assertCreated();
        [$one, $two, $three] = array_column($this->getJson("/api/v1/sales/invoices/{$invoice}")->json('data.gift_cards_sold'), 'id');

        // The third spent in part, on another invoice.
        $other = $this->issuedInvoice(['document_date' => '2026-11-20']);
        $this->postJson("/api/v1/sales/invoices/{$other}/gift-card-payments", ['code' => LoyaltyGiftCard::findOrFail($three)->code, 'amount' => '20.00'])->assertCreated();

        $this->credit($invoice, $line, '1.5', '50.00')->assertUnprocessable()->assertJsonPath('errors', ['lines.0.quantity' => ['A gift card is credited by whole cards.']]);
        $this->credit($invoice, $line, '1', '40.00')->assertUnprocessable()->assertJsonPath('errors', ['lines.0.unit_price' => ['A gift card is credited at the price it was sold for: 50.00.']]);
        $this->credit($invoice, $line, '3', '50.00')->assertUnprocessable()->assertJsonPath('errors', ['lines.0.quantity' => ['Only 2 of its gift cards can be credited: the others have been used.']]);

        // Two credited: the second and the first, emptied and disabled.
        $note = $this->credit($invoice, $line, '2', '50.00')->assertCreated()->json('data.id');
        $this->assertSame(['active', 'active', 'active'], array_column($this->getJson("/api/v1/sales/invoices/{$invoice}")->json('data.gift_cards_sold'), 'status'));
        $this->postJson("/api/v1/sales/credit-notes/{$note}/issue")->assertOk();
        $this->assertSame(['taken_back', 'taken_back', 'active'], array_column($this->getJson("/api/v1/sales/invoices/{$invoice}")->json('data.gift_cards_sold'), 'status'));
        $this->getJson("/api/v1/loyalty/gift-cards/{$two}")->assertJsonPath('data.status', 'disabled')->assertJsonPath('data.balance', '0.00')
            ->assertJsonPath('data.sale.taken_back_at', '2026-11-20T06:00:00+00:00');
        $this->getJson("/api/v1/loyalty/gift-cards/{$two}/entries")
            ->assertJsonPath('data.0.type', 'credited')
            ->assertJsonPath('data.0.amount', '-50.00')
            ->assertJsonPath('data.0.balance_after', '0.00')
            ->assertJsonPath('data.0.reason', 'Its sale INV-00001 credited');
        $this->assertTrue(ActivityLog::where('description', 'Took back gift card GC-00002: its sale INV-00001 credited')->exists());

        // The one left has been used: not credited.
        $this->credit($invoice, $line, '1', '50.00')->assertUnprocessable()->assertJsonPath('errors', ['lines.0.quantity' => ['Its gift cards have been used: a used gift card is not credited.']]);

        // The credit note voided: two new cards - those taken back stay so.
        $this->postJson("/api/v1/sales/credit-notes/{$note}/void", ['reason' => 'Mistake'])->assertOk();
        $sold = $this->getJson("/api/v1/sales/invoices/{$invoice}")->json('data.gift_cards_sold');
        $this->assertSame([[$one, 'taken_back'], [$two, 'taken_back'], [$three, 'active']], array_map(fn (array $card) => [$card['id'], $card['status']], array_slice($sold, 0, 3)));
        $this->assertSame([['GC-00004', 'active'], ['GC-00005', 'active']], array_map(fn (array $card) => [$card['number'], $card['status']], array_slice($sold, 3)));
    }

    public function test_credited_before_it_is_paid_an_invoice_gives_fewer_cards_and_voided_it_takes_back_all_never_one_used(): void
    {
        $gift    = $this->giftCard('30.00');
        $invoice = $this->issuedInvoice(['document_date' => '2026-11-20', 'lines' => [$this->giftLine($gift, '2', '30.00')]]);
        $this->postJson("/api/v1/sales/credit-notes/{$this->credit($invoice, $this->lineOf($invoice, 0), '1', '30.00')->assertCreated()->json('data.id')}/issue")->assertOk();
        $this->pay($invoice, $this->cash, '30.00', ['payment_date' => '2026-11-20'])->assertCreated();
        $this->assertSame(['GC-00001'], array_column($this->getJson("/api/v1/sales/invoices/{$invoice}")->json('data.gift_cards_sold'), 'number'));

        // Its payment reversed, then voided: its card taken back.
        $kept    = $this->issuedInvoice(['document_date' => '2026-11-20', 'lines' => [$this->giftLine($gift, '1', '30.00')]]);
        $payment = $this->pay($kept, $this->cash, '30.00', ['payment_date' => '2026-11-20'])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/sales/payments/{$payment}/reverse", ['reason' => 'Bounced'])->assertOk();
        $this->postJson("/api/v1/sales/invoices/{$kept}/void", ['reason' => 'Not wanted'])->assertOk();
        $this->assertSame([['GC-00002', 'taken_back']], array_map(fn (array $card) => [$card['number'], $card['status']], $this->getJson("/api/v1/sales/invoices/{$kept}")->json('data.gift_cards_sold')));
        $this->getJson('/api/v1/loyalty/gift-cards/'.LoyaltyGiftCard::where('number', 'GC-00002')->value('id').'/entries')->assertJsonPath('data.0.reason', 'Its sale INV-00002 voided');

        // One whose card has been spent is not voided.
        $spent   = $this->issuedInvoice(['document_date' => '2026-11-20', 'lines' => [$this->giftLine($gift, '1', '30.00')]]);
        $payment = $this->pay($spent, $this->cash, '30.00', ['payment_date' => '2026-11-20'])->assertCreated()->json('data.id');
        $card    = LoyaltyGiftCard::where('number', 'GC-00003')->firstOrFail();
        $other   = $this->issuedInvoice(['document_date' => '2026-11-20']);
        $this->postJson("/api/v1/sales/invoices/{$other}/gift-card-payments", ['code' => $card->code, 'amount' => '5.00'])->assertCreated();
        $this->postJson("/api/v1/sales/payments/{$payment}/reverse", ['reason' => 'Bounced'])->assertOk();
        $this->postJson("/api/v1/sales/invoices/{$spent}/void", ['reason' => 'Not wanted'])->assertStatus(409)
            ->assertJsonPath('message', 'Gift card GC-00003 it sold has been used, so it cannot be voided.');
        $this->assertNull($card->fresh()->taken_back_at);
    }

    public function test_a_gift_cards_line_takes_no_tax_even_given_one(): void
    {
        // Doc 21 Phase H2j: tax is charged on what a gift card pays for - its line given VAT, as a form from before might send, keeps none.
        $gift = $this->giftCard('50.00');
        $id   = $this->issuedInvoice(['document_date' => '2026-11-20', 'lines' => [[...$this->giftLine($gift, '1', '50.00'), 'tax_rate_id' => $this->vat->id], ...array_slice($this->invoice()['lines'], 0, 1)]]);

        $this->getJson("/api/v1/sales/invoices/{$id}")->assertOk()
            ->assertJsonPath('data.lines.0.tax_rate_id', null)
            ->assertJsonPath('data.lines.1.tax_rate_id', $this->vat->id)
            ->assertJsonPath('data.subtotal', '320.00')
            ->assertJsonPath('data.tax_total', '40.50')
            ->assertJsonPath('data.grand_total', '360.50');
    }

    public function test_a_programme_leaving_gift_cards_out_gives_no_points_for_them(): void
    {
        $gift  = $this->giftCard('50.00');
        $out   = $this->member(true);
        $in    = $this->member(false);
        $lines = [...$this->invoice()['lines'], $this->giftLine($gift, '1', '50.00')];

        // 295.00 of goods and 50.00 of a gift card: a Star for every 10 spent.
        $this->issuedInvoice(['document_date' => '2026-11-20', 'lines' => $lines]);
        $this->assertSame([[0, 29], [0, 34]], [$this->points($out), $this->points($in)]);
    }

    public function test_a_gift_card_sold_at_the_point_of_sale_is_given_as_it_is_paid_at_the_till(): void
    {
        ['cash' => $method] = $this->till();
        $gift = $this->giftCard('25.00');
        Http::preventStrayRequests();
        Http::fake(['*/forms/chromium/convert/html' => Http::response('%PDF-1.7 fake', 200, ['Content-Type' => 'application/pdf'])]);

        $sale   = ['contact_id' => $this->customer->id, 'lines' => [['item_id' => $gift, 'quantity' => '2']], 'total' => '50.00', 'payments' => [['method_id' => $method, 'amount' => '50.00']]];
        $answer = $this->postJson('/api/v1/pos/orders', $sale, ['Idempotency-Key' => 'till-sale-1'])->assertCreated()->assertJsonPath('data.gift_cards_owed', 0);

        $cards = LoyaltyGiftCard::orderBy('id')->get();
        $this->assertSame([['GC-00001', '25.00', 'active', 'sale'], ['GC-00002', '25.00', 'active', 'sale']], $cards->map(fn (LoyaltyGiftCard $card) => [$card->number, $card->balance, $card->status, $card->source])->all());
        $this->assertSame('R1-00001', $cards->first()->sale->number);

        // Phase H2i: the sale's answer gives each card it sold with its whole code.
        $codes = $cards->map(fn (LoyaltyGiftCard $card) => LoyaltyGiftCard::written($card->code))->all();
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{4}(-[A-Z0-9]{4}){3}$/', $codes[0]);
        $this->assertSame([
            ['number' => 'GC-00001', 'last4' => $cards[0]->last4, 'value' => '25.00', 'code' => $codes[0]],
            ['number' => 'GC-00002', 'last4' => $cards[1]->last4, 'value' => '25.00', 'code' => $codes[1]],
        ], $answer->json('data.gift_cards_sold'));

        // Kept for a repeat encrypted - the repeat given it again, nothing sold twice.
        $kept = IdempotencyKey::where('key', 'till-sale-1')->sole();
        $this->assertStringNotContainsString($codes[0], (string) $kept->getRawOriginal('response'));
        $this->assertStringContainsString($codes[0], (string) $kept->response);
        $this->postJson('/api/v1/pos/orders', $sale, ['Idempotency-Key' => 'till-sale-1'])->assertCreated()
            ->assertHeader('Idempotent-Replayed', 'true')->assertJsonPath('data.gift_cards_sold.1.code', $codes[1]);
        $this->assertSame(2, LoyaltyGiftCard::count());

        // The receipt's first copy gives the codes; a reprint, and the receipt e-mailed, their last four.
        $order   = $answer->json('data.id');
        $printed = function (): string {
            /** @var Request $request */
            [$request] = Http::recorded()->last();

            return (string) collect($request->data())->firstWhere('filename', 'index.html')['contents'];
        };
        $this->get("/api/v1/pos/orders/{$order}/receipt", ['Accept' => 'application/json'])->assertOk();
        $first = $printed();
        $this->assertStringContainsString('Gift card GC-00001', $first);
        $this->assertStringContainsString($codes[0], $first);
        $this->assertStringContainsString($codes[1], $first);
        $this->assertStringContainsString('Give a code when you pay with its card. Keep the codes safe: whoever has one can spend its card.', $first);

        $this->get("/api/v1/pos/orders/{$order}/receipt", ['Accept' => 'application/json'])->assertOk();
        $copy = $printed();
        $this->assertStringContainsString('REPRINT', $copy);
        $this->assertStringContainsString('Gift card GC-00002', $copy);
        $this->assertStringContainsString("••••-••••-••••-{$cards[1]->last4}", $copy);
        $this->assertStringNotContainsString($codes[0], $copy);
        $this->assertStringNotContainsString($codes[1], $copy);
        $this->assertStringContainsString('Their whole codes are on the first copy of this receipt.', $copy);

        $this->postJson("/api/v1/pos/orders/{$order}/receipt/email", ['to' => 'buyer@uddin.test'])->assertOk();
        $mailed = $printed();
        $this->assertStringNotContainsString('REPRINT', $mailed);
        $this->assertStringContainsString("••••-••••-••••-{$cards[0]->last4}", $mailed);
        $this->assertStringNotContainsString($codes[0], $mailed);
        $this->assertStringNotContainsString($codes[1], $mailed);
    }

    public function test_a_gift_card_sold_at_the_till_by_a_payment_that_waits_to_be_confirmed_is_given_once_it_is(): void
    {
        ['card' => $card, 'session' => $session] = $this->till(pending: true);
        $gift = $this->giftCard('25.00');

        // Phase H2i: none given yet - the answer says how many it gives once paid in full.
        $this->postJson('/api/v1/pos/orders', ['contact_id' => $this->customer->id, 'lines' => [['item_id' => $gift, 'quantity' => '2']], 'total' => '50.00', 'payments' => [['method_id' => $card, 'amount' => '50.00', 'reference' => 'AUTH-1']]])
            ->assertCreated()->assertJsonPath('data.gift_cards_sold', [])->assertJsonPath('data.gift_cards_owed', 2);
        $this->assertSame(0, LoyaltyGiftCard::count());

        $payment = $this->getJson("/api/v1/pos/sessions/{$session}/pending-payments")->assertOk()->json('data.0.payments.0.id');
        $this->postJson("/api/v1/pos/order-payments/{$payment}/confirm")->assertOk();
        $this->assertSame(['GC-00001', 'GC-00002'], LoyaltyGiftCard::orderBy('id')->pluck('number')->all());
    }

    /**
     * The Point of Sale on, with a register R1 at Dhaka taking cash - and,
     * $pending, a Card that waits to be confirmed - and its session open:
     * the methods' ids, and the session's.
     *
     * @return array{cash: int, card: ?int, session: int}
     */
    private function till(bool $pending = false): array
    {
        Currency::firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'is_default' => true, 'is_active' => true]);
        Application::create(['app_key' => 'pos', 'name' => 'Point of Sale', 'family_key' => 'pos', 'edition' => 'full', 'category_id' => Application::where('app_key', 'loyalty')->value('category_id'), 'sort_order' => 30, 'is_active' => true, 'status' => 'available'])
            ->packages()->attach(Package::pluck('id'));
        $dhaka = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK']);
        $this->business->paymentAccounts()->create(['type' => 'cash', 'name' => 'Shop Till', 'currency' => 'USD']);
        $this->postJson('/api/v1/apps/pos/activate')->assertOk();
        $cash = (int) $this->getJson('/api/v1/pos/registers/options')->assertOk()->json('data.payment_methods.0.id');
        $card = $pending ? (int) $this->postJson('/api/v1/business-settings/pos/payment-methods', [
            'name' => 'Card', 'type' => 'card', 'payment_account_id' => $this->business->paymentAccounts()->create(['type' => 'bank', 'name' => 'City Bank', 'currency' => 'USD'])->id, 'needs_reference' => true, 'confirms_later' => true,
        ])->assertCreated()->json('data.id') : null;
        $register = $this->postJson('/api/v1/pos/registers', ['name' => 'Front Counter', 'code' => 'R1', 'location_id' => $dhaka->id, 'currency' => 'USD', 'payment_method_ids' => array_values(array_filter([$cash, $card])), 'cashier_ids' => [$this->user->id]])->assertCreated()->json('data.id');
        $session  = $this->postJson('/api/v1/pos/sessions', ['pos_register_id' => $register, 'opening_float' => '50'])->assertCreated()->json('data.id');

        return ['cash' => $cash, 'card' => $card, 'session' => $session];
    }

    /** A gift card item worth $price, made through the API - its id. */
    private function giftCard(string $price): int
    {
        return $this->postJson('/api/v1/items', $this->giftCardPayload(['sale_price' => $price]))->assertCreated()->json('data.id');
    }

    private function giftCardPayload(array $more = []): array
    {
        return ['type' => 'gift_card', 'usage' => 'sales', 'name' => 'Gift Card', 'unit' => 'Card', 'sale_price' => '50.00', ...$more];
    }

    private function giftLine(int $item, string $quantity, string $price): array
    {
        return ['item_id' => $item, 'name' => 'Gift Card', 'quantity' => $quantity, 'unit' => 'Card', 'unit_price' => $price];
    }

    /** A credit note of $invoice's $line, a draft. */
    private function credit(int $invoice, int $line, string $quantity, string $price): TestResponse
    {
        return $this->postJson("/api/v1/sales/invoices/{$invoice}/credit-notes", [
            'document_date' => '2026-11-20',
            'reason'        => 'Returned',
            'lines'         => [['source_line_id' => $line, 'quantity' => $quantity, 'unit_price' => $price]],
        ]);
    }

    /** Uddin Traders, a member of a programme of Stars - one per 10 spent - that leaves gift cards out, or not: the membership's id. */
    private function member(bool $leavesOut): int
    {
        $programme = $this->postJson('/api/v1/loyalty/programmes', [
            'name' => $leavesOut ? 'Rewards Club' : 'Card Club', 'points_name' => 'Stars', 'earn_points' => 1, 'earn_per' => 10, 'starts_on' => '2026-11-01', 'exclude_gift_cards' => $leavesOut,
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/loyalty/programmes/{$programme}/activate")->assertOk();

        return $this->postJson('/api/v1/loyalty/members', ['programme_id' => $programme, 'contact_id' => $this->customer->id])->assertCreated()->json('data.id');
    }

    /** $member's points: [available, pending]. */
    private function points(int $member): array
    {
        $data = $this->getJson("/api/v1/loyalty/members/{$member}")->assertOk()->json('data');

        return [$data['available_points'], $data['pending_points']];
    }
}
