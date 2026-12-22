<?php

namespace Tests\Feature;

use App\Models\Admin\Currency;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\Item;
use App\Models\User\LoyaltyGiftCard;
use App\Models\User\LoyaltyGiftCardEntry;
use App\Models\User\PosOrder;
use App\Models\User\PosPaymentMethod;
use App\Models\User\User;
use App\Models\User\Workspace;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\OffersLoyalty;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase H2c: gift cards taken at the Point of Sale (21.27) - a card's
 * balance checked at the register; a sale paid by cards before the
 * register's methods, or by cards alone, each locked and checked again;
 * cards that cannot pay refused with nothing made; codes counted with Check
 * a Code's 30 tries a minute; the receipt's rows and the session's report; a
 * return paid back giving back to the cards first - by the sale's own method
 * for one paid by cards alone - and nothing when kept as credit; what stands
 * of a payment given back by hand after.
 *
 * Gift cards: A, $50.00, and B, $100.00, active; C, $20.00, not yet active.
 */
class LoyaltyGiftCardPosTest extends TestCase
{
    use OffersLoyalty;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const ORDERS = '/api/v1/pos/orders';

    private const RETURNS = '/api/v1/pos/returns';

    private const CHECK = '/api/v1/pos/sell/gift-card';

    private User $user;

    private Workspace $business;

    private Contact $walkIn;

    private Contact $customer;

    private Item $mug;

    private int $cash;

    private int $session;

    /** @var array<string, array{id: int, code: string, number: string, last4: string}> */
    private array $cards = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Currency::firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'is_default' => true, 'is_active' => true]);
        $this->offerLoyalty();
        Application::create(['app_key' => 'pos', 'name' => 'Point of Sale', 'family_key' => 'pos', 'edition' => 'full', 'category_id' => Application::where('app_key', 'loyalty')->value('category_id'), 'sort_order' => 30, 'is_active' => true, 'status' => 'available'])
            ->packages()->attach(Package::pluck('id'));

        $this->travelTo(Carbon::parse('2026-12-19 10:00:00', 'UTC'));
        $this->user     = $this->signIn(User::factory()->create(['first_name' => 'Nadia', 'last_name' => 'Karim']));
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD', 'tax_mode' => 'later'])->save();
        $dhaka = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK']);
        $this->business->paymentAccounts()->create(['type' => 'cash', 'name' => 'Shop Till', 'currency' => 'USD']);

        $this->postJson('/api/v1/apps/loyalty/activate')->assertOk();
        $this->postJson('/api/v1/apps/pos/activate')->assertOk();
        $this->cash = (int) $this->getJson('/api/v1/pos/registers/options')->assertOk()->json('data.payment_methods.0.id');

        $this->walkIn   = $this->business->contacts()->create(['contact_type' => 'individual', 'role' => 'customer', 'name' => 'Walk-in Customer']);
        $this->customer = $this->business->contacts()->create(['contact_type' => 'individual', 'role' => 'customer', 'name' => 'Rafi Ahmed']);
        $this->business->posSetting()->firstOrFail()->update(['walk_in_contact_id' => $this->walkIn->id]);
        $this->mug = $this->business->items()->create(['type' => 'physical', 'usage' => 'both', 'name' => 'Mug', 'unit' => 'Piece', 'sale_price' => '8.00']);

        $register = $this->postJson('/api/v1/pos/registers', ['name' => 'Front Counter', 'code' => 'R1', 'location_id' => $dhaka->id, 'currency' => 'USD', 'payment_method_ids' => [$this->cash], 'cashier_ids' => [$this->user->id]])
            ->assertCreated()->json('data.id');
        $this->session = $this->postJson('/api/v1/pos/sessions', ['pos_register_id' => $register, 'opening_float' => '50'])->assertCreated()->json('data.id');

        foreach (['A' => [50, 'active'], 'B' => [100, 'active'], 'C' => [20, 'inactive']] as $name => [$value, $status]) {
            $card               = $this->postJson('/api/v1/loyalty/gift-cards', ['value' => $value, 'status' => $status])->assertCreated()->json('data');
            $this->cards[$name] = ['id' => $card['id'], 'code' => $card['code'], 'number' => $card['number'], 'last4' => $card['last4']];
        }
    }

    public function test_a_cards_balance_is_checked_at_the_register_and_sales_take_cards_before_the_registers_methods(): void
    {
        // As the customer gives it: small letters, no dashes.
        $this->postJson(self::CHECK, ['code' => strtolower(str_replace('-', '', $this->cards['A']['code']))])->assertOk()
            ->assertExactJson(['data' => ['number' => 'GC-00001', 'last4' => $this->cards['A']['last4'], 'state' => 'active', 'balance' => '50.00', 'currency' => 'USD', 'expires_on' => null]]);
        $this->postJson(self::CHECK, ['code' => $this->cards['C']['code']])->assertOk()->assertJsonPath('data.state', 'inactive');
        $this->postJson(self::CHECK, ['code' => 'ABCD-EFGH-JKLM-NPQR'])->assertUnprocessable()->assertJsonPath('errors.code.0', 'No gift card has this code.');
        $this->assertSame(1, ActivityLog::where('description', 'Checked gift card GC-00001\'s balance at the register "Front Counter" (R1)')->count());

        // Three mugs, 24.00: 20.00 from card A, 4.00 in cash.
        $order = $this->sell('3', '24.00', ['gift_cards' => [['code' => $this->cards['A']['code'], 'amount' => '20']]], '4.00')->assertCreated()
            ->assertJsonPath('data.gift_cards', [['number' => 'GC-00001', 'last4' => $this->cards['A']['last4'], 'amount' => '20.00', 'left' => '30.00']])
            ->json('data.id');
        $sale    = PosOrder::findOrFail($order);
        $invoice = $sale->invoice;
        $this->assertSame(['20.00', '20.00', '4.00', '0.00', 'paid'], [(string) $sale->gift_card_amount, (string) $invoice->gift_card_amount, (string) $invoice->amount_paid, (string) $invoice->balance_due, $invoice->payment_status]);
        $this->assertSame(['30.00', 'active'], $this->card('A'));
        $this->assertSame(1, LoyaltyGiftCardEntry::where(['gift_card_id' => $this->cards['A']['id'], 'type' => 'redeemed', 'sales_document_id' => $invoice->id, 'amount' => '-20.00'])->count());
        $this->assertSame(1, ActivityLog::where('description', 'like', 'Sold R1-00001 % for USD 24.00: Gift card GC-00001 20.00, % 4.00')->count());
        $this->assertSame(1, ActivityLog::where('description', 'Took $20.00 from gift card GC-00001 for sale R1-00001')->count());

        // Five mugs, 40.00, by cards alone - what is left of A, and 10.00 of B: no method needed.
        $this->sell('5', '40.00', ['gift_cards' => [['code' => $this->cards['A']['code'], 'amount' => '30'], ['code' => $this->cards['B']['code'], 'amount' => '10']]], null)->assertCreated()
            ->assertJsonPath('data.payments', [])
            ->assertJsonPath('data.gift_cards.1', ['number' => 'GC-00002', 'last4' => $this->cards['B']['last4'], 'amount' => '10.00', 'left' => '90.00']);
        $this->assertSame([['0.00', 'used'], ['90.00', 'active']], [$this->card('A'), $this->card('B')]);

        // The session's report counts them: no money in the drawer.
        $this->getJson("/api/v1/pos/sessions/{$this->session}")->assertOk()
            ->assertJsonPath('data.totals.gift_cards', '60.00')
            ->assertJsonPath('data.totals.cash_sales', '4.00');
    }

    public function test_cards_that_cannot_pay_are_refused_with_nothing_made_and_codes_are_counted(): void
    {
        $card = fn (string $name, string $amount) => ['code' => $this->cards[$name]['code'], 'amount' => $amount];
        $refused = [
            [[$card('C', '5')], 'gift_cards.0.code', 'It is not active yet: make it active first.'],
            [[['code' => 'ABCD-EFGH-JKLM-NPQR', 'amount' => '5']], 'gift_cards.0.code', 'No gift card has this code.'],
            [[$card('A', '60')], 'gift_cards.0.amount', 'It has $50.00 left: take no more from it.'],
            [[$card('A', '5'), $card('A', '5')], 'gift_cards.1.code', 'Gift card GC-00001 is in the sale already.'],
            [[$card('A', '20'), $card('B', '10')], 'gift_cards', 'The gift cards pay USD 30.00: the sale leaves USD 24.00 to pay.'],
        ];

        foreach ($refused as [$cards, $field, $message]) {
            $this->sell('3', '24.00', ['gift_cards' => $cards], '24.00')->assertUnprocessable()->assertJsonValidationErrors([$field => $message]);
        }

        $this->sell('3', '24.00', ['gift_cards' => array_fill(0, 6, $card('A', '1'))], '18.00')->assertUnprocessable()->assertJsonPath('errors.gift_cards.0', 'A sale takes up to 5 gift cards.');
        $this->assertSame(0, PosOrder::count());
        $this->assertSame(['50.00', 'active'], $this->card('A'));

        // Loyalty off: no gift card is taken - nor checked.
        $this->postJson('/api/v1/apps/loyalty/deactivate')->assertOk();
        $this->sell('3', '24.00', ['gift_cards' => [$card('A', '5')]], '19.00')->assertUnprocessable()->assertJsonPath('errors.gift_cards.0', 'Gift cards are taken while the Loyalty app is on.');
        $this->postJson(self::CHECK, ['code' => $this->cards['A']['code']])->assertUnprocessable()->assertJsonPath('errors.code.0', 'Gift cards are taken while the Loyalty app is on.');
        $this->postJson('/api/v1/apps/loyalty/activate')->assertOk();

        // The codes typed in sales and checked count together: 30 a minute.
        while ($this->postJson(self::CHECK, ['code' => $this->cards['A']['code']])->status() === 200) {
            // Checked until the minute's tries are spent.
        }
        $this->sell('3', '24.00', ['gift_cards' => [$card('A', '5')]], '19.00')->assertTooManyRequests()
            ->assertJsonPath('message', 'Too many gift card codes were tried: wait a minute, then try again.');
        $this->travel(61)->seconds();
        $this->sell('3', '24.00', ['gift_cards' => [$card('A', '5')]], '19.00')->assertCreated();
    }

    public function test_a_return_paid_back_gives_back_to_the_cards_first_and_the_receipts_show_them(): void
    {
        Http::preventStrayRequests();
        Http::fake(['*/forms/chromium/convert/html' => Http::response('%PDF-1.7 fake', 200, ['Content-Type' => 'application/pdf'])]);
        $last4 = $this->cards['A']['last4'];

        $order = $this->sell('3', '24.00', ['gift_cards' => [['code' => $this->cards['A']['code'], 'amount' => '20']]], '4.00')->assertCreated()->json('data.id');
        $this->get(self::ORDERS."/{$order}/receipt", ['Accept' => 'application/json'])->assertOk();
        $this->assertMatchesRegularExpression("#<td>Gift card ••••{$last4}</td><td class=\"num\">[^<]*20\\.00</td>#u", $this->html());
        $this->assertMatchesRegularExpression('#Left on it [^<]*30\.00#u', $this->html());

        // One mug back, refunded in cash: its 8.00 goes back to the card - no cash out.
        $line = $this->getJson(self::RETURNS.'/lookup?receipt=R1-00001')->assertOk()->assertJsonPath('data.paid_by', ['Gift card', 'Cash'])->json('data.lines.0.line_id');
        $first = $this->giveBack($order, $line, '1', 'cash')->assertCreated()
            ->assertJsonPath('data.gift_cards_back', '8.00')
            ->assertJsonPath('data.refunded', '0.00')->json('data.id');
        $this->assertSame(['38.00', 'active'], $this->card('A'));
        $payment = LoyaltyGiftCardEntry::where(['gift_card_id' => $this->cards['A']['id'], 'type' => 'redeemed'])->value('id');
        $this->assertSame(1, LoyaltyGiftCardEntry::where(['type' => 'restored', 'restores_entry_id' => $payment, 'amount' => '8.00', 'reason' => 'Returned with RT-00001'])->count());
        $this->assertSame(1, ActivityLog::where('description', 'like', 'Took back RT-00001 from R1-00001 % for USD 8.00: gift card GC-00001 8.00 - %')->count());
        $this->get(self::RETURNS."/{$first}/receipt", ['Accept' => 'application/json'])->assertOk();
        $this->assertMatchesRegularExpression("#<td>Back to gift card ••••{$last4}</td><td class=\"num\">[^<]*8\\.00</td>#u", $this->html());

        // Two more: the 12.00 that stands goes back to the card, and the 4.00 left is paid out in cash.
        $this->giveBack($order, $line, '2', 'cash')->assertCreated()->assertJsonPath('data.gift_cards_back', '12.00')->assertJsonPath('data.refunded', '4.00');
        $this->assertSame(['50.00', 'active'], $this->card('A'));
        $invoice = PosOrder::findOrFail($order)->invoice->fresh();
        $this->assertSame(['0.00', '4.00', '24.00'], [(string) $invoice->gift_card_amount, (string) $invoice->refunded_amount, (string) $invoice->credited_amount]);

        // On the invoice, the payment is given back now - all of it.
        $this->getJson("/api/v1/sales/invoices/{$invoice->id}")->assertOk()
            ->assertJsonPath('data.gift_card_payments.0.given_back', '20.00')
            ->assertJsonPath('data.gift_card_payments.0.given_back_on', '2026-12-19');
    }

    public function test_a_sale_paid_by_cards_alone_goes_back_to_them_by_its_own_method_and_not_when_kept_as_credit(): void
    {
        $order = $this->sell('3', '24.00', ['gift_cards' => [['code' => $this->cards['B']['code'], 'amount' => '24']]], null)->assertCreated()->json('data.id');
        $line  = $this->getJson(self::RETURNS.'/lookup?receipt=R1-00001')->assertOk()->assertJsonPath('data.paid_by', ['Gift card'])->json('data.lines.0.line_id');
        $this->getJson(self::ORDERS)->assertOk()->assertJsonPath('data.0.paid_by', ['Gift card']);

        // Kept as the customer's credit: nothing goes back to the card.
        $this->giveBack($order, $line, '1', 'credit')->assertCreated()->assertJsonPath('data.gift_cards_back', '0.00');
        $this->assertSame(['76.00', 'active'], $this->card('B'));

        // By its own method - its gift card: 8.00 back to it, nothing in money.
        $this->giveBack($order, $line, '1', 'original')->assertCreated()
            ->assertJsonPath('data.gift_cards_back', '8.00')
            ->assertJsonPath('data.refunded', '0.00')
            ->assertJsonPath('data.refunded_by', 'Gift card');
        $this->assertSame(['84.00', 'active'], $this->card('B'));

        // What stands of the payment - 16.00 - given back by hand on the invoice: once.
        $invoice = PosOrder::findOrFail($order)->sales_document_id;
        $payment = $this->getJson("/api/v1/sales/invoices/{$invoice}")->assertOk()
            ->assertJsonPath('data.gift_card_payments.0.given_back', '8.00')
            ->assertJsonPath('data.gift_card_payments.0.given_back_on', null)
            ->json('data.gift_card_payments.0.id');
        $this->postJson("/api/v1/sales/invoices/{$invoice}/gift-card-payments/{$payment}/give-back")->assertOk()
            ->assertJsonPath('data.given_back', '24.00');
        $this->assertSame(['100.00', 'active'], $this->card('B'));
        $this->postJson("/api/v1/sales/invoices/{$invoice}/gift-card-payments/{$payment}/give-back")->assertUnprocessable()
            ->assertJsonPath('errors.payment.0', 'It has been given back already.');
    }

    /** Gift card $name's balance and where it stands. */
    /** Doc 18 section 18.10: a sale waiting for the rest of its payment holds what its gift card paid, and gives it back as it is cancelled. */
    public function test_a_sale_waiting_for_its_payment_holds_its_gift_card_until_it_is_cancelled(): void
    {
        PosPaymentMethod::query()->update(['confirms_later' => true]);
        $sell = fn () => $this->sell('10', '80.00', ['gift_cards' => [['code' => $this->cards['A']['code'], 'amount' => '50.00']]], '30.00')->assertCreated()->assertJsonPath('data.status', 'payment_pending')->json('data.id');

        $first = $sell();
        $this->assertSame('0.00', $this->card('A')[0]);
        $this->postJson(self::ORDERS."/{$first}/cancel", ['reason' => 'It never came'])->assertOk();
        $this->assertSame(['50.00', 'active'], $this->card('A'));
        $this->assertSame(['paid' => '0.00', 'due' => '0.00'], ['paid' => (string) PosOrder::findOrFail($first)->invoice->amount_paid, 'due' => (string) PosOrder::findOrFail($first)->invoice->balance_due]);

        // Taken again by the next, and spent once that one is confirmed.
        $second = $sell();
        $this->postJson('/api/v1/pos/order-payments/'.PosOrder::findOrFail($second)->payments()->sole()->id.'/confirm')->assertOk()->assertJsonPath('message', 'The Cash payment for R1-00002 is confirmed. The sale is completed.');
        $this->assertSame(['0.00', 'paid', '30.00'], [$this->card('A')[0], PosOrder::findOrFail($second)->invoice->payment_status, (string) PosOrder::findOrFail($second)->invoice->payments()->sole()->amount]);
    }

    private function card(string $name): array
    {
        $card = LoyaltyGiftCard::findOrFail($this->cards[$name]['id']);

        return [(string) $card->balance, $card->stateOn('2026-12-19')];
    }

    /** The last PDF's page sent to be made. */
    private function html(): string
    {
        /** @var Request $request */
        [$request] = Http::recorded()->last();

        return (string) collect($request->data())->firstWhere('filename', 'index.html')['contents'];
    }

    /** $quantity mugs to Rafi Ahmed for $total - with $fields - and $cash of it in cash, if any. */
    private function sell(string $quantity, string $total, array $fields, ?string $cash): TestResponse
    {
        return $this->postJson(self::ORDERS, [
            'contact_id' => $this->customer->id, 'lines' => [['item_id' => $this->mug->id, 'quantity' => $quantity]], 'total' => $total,
            'payments'   => $cash === null ? [] : [['method_id' => $this->cash, 'amount' => $cash]], ...$fields,
        ]);
    }

    /** $quantity of the sale's line $line brought back, paid back by $refund. */
    private function giveBack(int $order, int $line, string $quantity, string $refund): TestResponse
    {
        return $this->postJson(self::RETURNS, ['order_id' => $order, 'lines' => [['line_id' => $line, 'quantity' => $quantity, 'condition' => 'resellable']], 'reason' => 'Chipped', 'refund' => $refund]);
    }
}
