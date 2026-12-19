<?php

namespace Tests\Feature;

use App\Models\Admin\Currency;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\LoyaltyGiftCard;
use App\Models\User\LoyaltyGiftCardEntry;
use App\Models\User\SalesDocument;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use App\Services\Documents\DocumentFormat;
use App\Services\Documents\DocumentSheet;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\MakesSalesDocuments;
use Tests\Concerns\OffersLoyalty;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase H2a: gift cards taken as a payment on Sales invoices (21.27) -
 * found by their code, active and in the invoice's currency, never paying
 * more than they have left nor than the invoice owes; settling it as credit
 * applied does, with no money into an account; given back, the invoice owes
 * it again; while any stands, the invoice is not voided.
 *
 * The base invoice is INV-00001 for 335.50 (MakesSalesDocuments).
 */
class LoyaltyGiftCardPaymentsTest extends TestCase
{
    use MakesSalesDocuments;
    use OffersLoyalty;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private User $user;

    private Workspace $business;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->offerLoyalty();
        // The full Sales app offered too: the Invoice and Payment Report is its (Doc 16 Phase H3c).
        $full = Application::create(['app_key' => 'sales', 'name' => 'Sales', 'family_key' => 'sales', 'edition' => 'full', 'category_id' => Application::query()->where('app_key', 'sales')->value('category_id'), 'sort_order' => 10, 'is_active' => true, 'status' => 'available']);
        $full->packages()->attach(Package::pluck('id'));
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
        $this->postJson('/api/v1/apps/loyalty/activate')->assertOk();
    }

    public function test_a_gift_card_pays_part_of_an_invoice_as_credit_does_and_given_back_the_invoice_owes_it_again(): void
    {
        $invoice = $this->issuedInvoice(['document_date' => '2026-11-20']);
        [$cardId, $code] = $this->card('100');

        // Offered after Record Payment, while Loyalty is on.
        $actions = $this->getJson("/api/v1/sales/invoices/{$invoice}")->json('data.actions');
        $this->assertSame(array_search('record_payment', $actions, true) + 1, array_search('pay_by_gift_card', $actions, true));

        // Typed as the customer reads it: spaces, dashes and small letters are all one.
        $paid = $this->payBy($invoice, ' '.strtolower(substr($code, 0, 9)).' '.substr($code, 9), '60')->assertCreated()
            ->assertJsonPath('message', 'Paid by gift card GC-00001.')
            ->assertJsonPath('data.card', ['id' => $cardId, 'number' => 'GC-00001', 'last4' => substr(LoyaltyGiftCard::normalize($code), -4)])
            ->assertJsonPath('data.amount', '60.00')
            ->assertJsonPath('data.paid_on', '2026-11-20')
            ->assertJsonPath('data.by', 'Nadia Karim')
            ->assertJsonPath('data.given_back_on', null);
        $this->assertStringNotContainsString(LoyaltyGiftCard::normalize($code), $paid->getContent());
        $payment = $paid->json('data.id');

        // Settled as credit applied is: no money came in, so nothing is paid - and none of it can be refunded as money.
        $this->getJson("/api/v1/sales/invoices/{$invoice}")->assertOk()
            ->assertJsonPath('data.amount_paid', '0.00')
            ->assertJsonPath('data.gift_card_amount', '60.00')
            ->assertJsonPath('data.balance_due', '275.50')
            ->assertJsonPath('data.payment_status', 'partially_paid')
            ->assertJsonPath('data.gift_card_payments.0.id', $payment)
            ->assertJsonPath('data.gift_card_payments.0.amount', '60.00');
        $this->getJson("/api/v1/loyalty/gift-cards/{$cardId}")->assertOk()->assertJsonPath('data.balance', '40.00');
        $this->getJson("/api/v1/loyalty/gift-cards/{$cardId}/entries")->assertOk()
            ->assertJsonPath('data.0.type', 'redeemed')
            ->assertJsonPath('data.0.amount', '-60.00')
            ->assertJsonPath('data.0.balance_after', '40.00')
            ->assertJsonPath('data.0.invoice', ['id' => $invoice, 'number' => 'INV-00001'])
            ->assertJsonPath('data.1.invoice', null);

        // Never more than it has left, nor than the invoice owes.
        $this->payBy($invoice, $code, '40.01')->assertUnprocessable()->assertJsonPath('errors.amount.0', 'It has $40.00 left: take no more from it.');
        [, $big] = $this->card('300');
        $this->payBy($invoice, $big, '275.51')->assertUnprocessable()->assertJsonPath('errors.amount.0', 'Invoice INV-00001 owes $275.50: take no more.');

        // Its PDF takes it off on a line of its own.
        $rows = app(DocumentSheet::class)->totals(SalesDocument::find($invoice), new DocumentFormat('d M Y', 'comma_dot'), 'USD');
        $this->assertSame([['Gift Cards', "\u{2212}$60.00", false], ['Balance Due', '$275.50', true]], array_slice($rows, -2));

        // Not voided while a gift card pays part of it.
        $this->postJson("/api/v1/sales/invoices/{$invoice}/void", ['reason' => 'Mistake'])->assertStatus(409);

        // The rest in money: paid.
        $this->pay($invoice, $this->account(), '275.50', ['payment_date' => '2026-11-20'])->assertCreated();
        $this->getJson("/api/v1/sales/invoices/{$invoice}")->assertJsonPath('data.payment_status', 'paid')->assertJsonPath('data.balance_due', '0.00');

        // Given back: the card has it again, and the invoice owes it.
        $this->postJson("/api/v1/sales/invoices/{$invoice}/gift-card-payments/{$payment}/give-back")->assertOk()
            ->assertJsonPath('message', 'Given back to gift card GC-00001.')
            ->assertJsonPath('data.id', $payment)
            ->assertJsonPath('data.given_back_on', '2026-11-20')
            ->assertJsonPath('data.given_back_by', 'Nadia Karim');
        $this->getJson("/api/v1/sales/invoices/{$invoice}")
            ->assertJsonPath('data.gift_card_amount', '0.00')
            ->assertJsonPath('data.amount_paid', '275.50')
            ->assertJsonPath('data.balance_due', '60.00')
            ->assertJsonPath('data.payment_status', 'partially_paid')
            ->assertJsonPath('data.gift_card_payments.0.given_back_on', '2026-11-20');
        $this->getJson("/api/v1/loyalty/gift-cards/{$cardId}")->assertJsonPath('data.balance', '100.00');

        $back = LoyaltyGiftCardEntry::query()->where('type', LoyaltyGiftCardEntry::RESTORED)->sole();
        $this->assertSame([$cardId, '60.00', '100.00', $invoice, $payment], [$back->gift_card_id, $back->amount, $back->balance_after, $back->sales_document_id, $back->restores_entry_id]);

        // Once.
        $this->postJson("/api/v1/sales/invoices/{$invoice}/gift-card-payments/{$payment}/give-back")->assertUnprocessable()
            ->assertJsonPath('errors.payment.0', 'It has been given back already.');
        $this->postJson("/api/v1/sales/invoices/{$invoice}/gift-card-payments/999/give-back")->assertNotFound();

        $this->assertSame([
            'Issued gift card GC-00001 for $100.00',
            'Took $60.00 from gift card GC-00001 for invoice INV-00001',
            'Issued gift card GC-00002 for $300.00',
            'Gave $60.00 back to gift card GC-00001 from invoice INV-00001',
        ], ActivityLog::query()->where('model_type', LoyaltyGiftCard::class)->orderBy('id')->pluck('description')->all());
    }

    public function test_an_invoice_paid_by_gift_cards_alone_is_paid_and_voided_once_they_are_given_back(): void
    {
        $invoice = $this->issuedInvoice(['document_date' => '2026-11-20']);
        [, $first]  = $this->card('300');
        [, $second] = $this->card('50');

        $one = $this->payBy($invoice, $first, '300')->assertCreated()->json('data.id');
        $two = $this->payBy($invoice, $second, '35.50')->assertCreated()->json('data.id');

        $this->getJson("/api/v1/sales/invoices/{$invoice}")->assertOk()
            ->assertJsonPath('data.gift_card_amount', '335.50')
            ->assertJsonPath('data.balance_due', '0.00')
            ->assertJsonPath('data.payment_status', 'paid')
            ->assertJsonCount(2, 'data.gift_card_payments');

        // Owed nothing, it takes nothing more - and offers no gift card.
        $this->assertNotContains('pay_by_gift_card', $this->getJson("/api/v1/sales/invoices/{$invoice}")->json('data.actions'));
        $this->payBy($invoice, $second, '1')->assertUnprocessable()
            ->assertJsonPath('errors.amount.0', 'Only an issued invoice with something still to pay takes a payment.');

        $this->postJson("/api/v1/sales/invoices/{$invoice}/void", ['reason' => 'Mistake'])->assertStatus(409);

        $this->postJson("/api/v1/sales/invoices/{$invoice}/gift-card-payments/{$one}/give-back")->assertOk();
        $this->postJson("/api/v1/sales/invoices/{$invoice}/gift-card-payments/{$two}/give-back")->assertOk();

        $this->postJson("/api/v1/sales/invoices/{$invoice}/void", ['reason' => 'Mistake'])->assertOk();
        $this->assertSame(['300.00', '50.00'], LoyaltyGiftCard::query()->orderBy('id')->pluck('balance')->map(fn ($balance) => (string) $balance)->all());
    }

    public function test_a_card_that_cannot_pay_says_why_and_nothing_moves(): void
    {
        $invoice = $this->issuedInvoice(['document_date' => '2026-11-20']);
        [$inactive, $asleep]   = $this->card('50', ['status' => 'inactive']);
        [$disabled, $off]      = $this->card('50');
        [$expired, $passed]    = $this->card('50');
        [$used, $empty]        = $this->card('50');
        [$euro, $foreign]      = $this->card('50');

        $this->postJson("/api/v1/loyalty/gift-cards/{$disabled}/disable", ['reason' => 'Lost'])->assertOk();
        LoyaltyGiftCard::query()->whereKey($expired)->update(['expires_on' => '2026-11-19']);
        LoyaltyGiftCard::query()->whereKey($used)->update(['balance' => '0.00']);
        LoyaltyGiftCard::query()->whereKey($euro)->update(['currency' => 'EUR']);

        foreach ([
            [$asleep, 'It is not active yet: make it active first.'],
            [$off, 'It is disabled.'],
            [$passed, 'Its last day has passed.'],
            [$empty, 'Nothing is left on it.'],
            [$foreign, 'It holds EUR: it pays invoices in EUR alone.'],
            ['GC00-0000-0000-0000', 'No gift card has this code.'],
            ['ABCD', 'No gift card has this code.'],
        ] as [$code, $refusal]) {
            $this->payBy($invoice, $code, '10')->assertUnprocessable()->assertJsonPath('errors.code.0', $refusal);
        }

        $this->payBy($invoice, '', '0')->assertUnprocessable()
            ->assertJsonPath('errors.code.0', "Enter the gift card's code.")
            ->assertJsonPath('errors.amount.0', 'It pays more than nothing.');
        $this->payBy($invoice, $off, '10.005')->assertUnprocessable()->assertJsonPath('errors.amount.0', 'The amount has at most two decimal places.');

        // A draft takes no payment.
        [, $good] = $this->card('50');
        $draft = $this->draft('invoices', ['document_date' => '2026-11-20']);
        $this->payBy($draft, $good, '10')->assertUnprocessable()
            ->assertJsonPath('errors.amount.0', 'Only an issued invoice with something still to pay takes a payment.');

        // While Loyalty is off, no gift card is taken - Sales goes on.
        $this->postJson('/api/v1/apps/loyalty/deactivate')->assertOk();
        $this->payBy($invoice, $good, '10')->assertUnprocessable()->assertJsonPath('errors.code.0', 'Gift cards are taken while the Loyalty app is on.');
        $actions = $this->getJson("/api/v1/sales/invoices/{$invoice}")->json('data.actions');
        $this->assertContains('record_payment', $actions);
        $this->assertNotContains('pay_by_gift_card', $actions);

        $this->assertSame(0, LoyaltyGiftCardEntry::query()->where('type', LoyaltyGiftCardEntry::REDEEMED)->count());
        $this->assertSame('0.00', (string) SalesDocument::query()->find($invoice)->gift_card_amount);
    }

    public function test_paying_by_gift_card_takes_record_payments_and_giving_back_reverse_payments(): void
    {
        $invoice = $this->issuedInvoice(['document_date' => '2026-11-20']);
        [, $code] = $this->card('50');
        $payment  = $this->payBy($invoice, $code, '10')->assertCreated()->json('data.id');

        Sanctum::actingAs($this->member(['sales.invoices.view']));
        $this->payBy($invoice, $code, '10')->assertForbidden();
        $this->postJson("/api/v1/sales/invoices/{$invoice}/gift-card-payments/{$payment}/give-back")->assertForbidden();
        // What it paid is hidden from whoever does not see Sales values; no gift card is offered to them.
        $this->getJson("/api/v1/sales/invoices/{$invoice}")->assertOk()
            ->assertJsonPath('data.actions', fn (array $actions) => ! in_array('pay_by_gift_card', $actions, true))
            ->assertJsonPath('data.gift_card_payments.0.amount', null)
            ->assertJsonPath('data.gift_card_payments.0.card.number', 'GC-00001')
            ->assertJsonPath('data.gift_card_amount', null);

        Sanctum::actingAs($this->member(['sales.invoices.view', 'sales.payments.record', 'payment_accounts.view']));
        $this->payBy($invoice, $code, '10')->assertCreated();
        $this->postJson("/api/v1/sales/invoices/{$invoice}/gift-card-payments/{$payment}/give-back")->assertForbidden();

        Sanctum::actingAs($this->member(['sales.invoices.view', 'sales.payments.reverse', 'payment_accounts.view']));
        $this->postJson("/api/v1/sales/invoices/{$invoice}/gift-card-payments/{$payment}/give-back")->assertOk();

        // Another business's invoice is not found.
        $this->signIn($this->user);
        $other = $this->user->workspaces()->create(['name' => 'Second Business']);
        $this->postJson("/api/v1/sales/invoices/{$invoice}/gift-card-payments", ['code' => $code, 'amount' => '10'], $this->pick($other))->assertNotFound();
    }

    public function test_the_sales_reports_count_what_gift_cards_paid_and_the_customers_statement_shows_it(): void
    {
        // The full Sales app's, for the Invoice and Payment Report.
        $this->postJson('/api/v1/apps/sales/activate')->assertOk();
        $invoice     = $this->issuedInvoice(['document_date' => '2026-11-20']);
        $outstanding = '/api/v1/reports/outstanding-invoices?as_of=2026-11-20';
        $payments    = '/api/v1/reports/invoice-payments?range=this_year';
        $statement   = "/api/v1/reports/contact-statement?contact_id={$this->customer->id}&date_from=2026-11-01&date_to=2026-11-30";
        $columns     = fn (string $report) => array_column($this->getJson($report)->assertOk()->json('data.columns'), 'key');

        // Until a gift card pays an invoice, no report shows a Gift Cards column.
        $this->assertNotContains('gift_cards', $columns($outstanding));
        $this->assertNotContains('gift_cards', $columns($payments));

        [, $code] = $this->card('100');
        $payment  = $this->payBy($invoice, $code, '60')->assertCreated()->json('data.id');

        $owed = $this->getJson($outstanding)->assertOk()->json('data');
        $this->assertContains('gift_cards', array_column($owed['columns'], 'key'));
        $this->assertSame(['INV-00001', '0.00', '60.00', '275.50', 'Partially Paid'], [$owed['rows'][0]['number'], $owed['rows'][0]['payments'], $owed['rows'][0]['gift_cards'], $owed['rows'][0]['outstanding'], $owed['rows'][0]['payment_status']]);

        $paid = $this->getJson($payments)->assertOk()->json('data');
        $this->assertContains('gift_cards', array_column($paid['columns'], 'key'));
        $this->assertSame(['0.00', '60.00', '275.50', 'Partially Paid'], [$paid['rows'][0]['payments'], $paid['rows'][0]['gift_cards'], $paid['rows'][0]['outstanding'], $paid['rows'][0]['status']]);
        $this->assertSame('60.00', $paid['totals']['gift_cards']);
        $this->assertStringEndsWith('Gift cards are what gift cards paid, less what was given back.', $paid['notes'][0]);

        // The customer's statement: the gift card lowers what they owe, as a payment does.
        $lines = $this->getJson($statement)->assertOk()->json('data');
        $this->assertSame(['Invoice', '335.50', '275.50', '335.50'], [$lines['rows'][1]['type'], $lines['rows'][1]['debit'], $lines['rows'][1]['outstanding'], $lines['rows'][1]['balance']]);
        $this->assertSame(['Gift Card', 'GC-00001', '60.00', '0.00', '275.50', "/sales/invoices/{$invoice}"], [$lines['rows'][2]['type'], $lines['rows'][2]['number'], $lines['rows'][2]['payment'], $lines['rows'][2]['debit'], $lines['rows'][2]['balance'], $lines['rows'][2]['link']]);
        $this->assertStringEndsWith('Gift cards taken as payments count as payments; given back, they are debits.', $lines['notes'][0]);

        // Given back, it is owed again.
        $this->postJson("/api/v1/sales/invoices/{$invoice}/gift-card-payments/{$payment}/give-back")->assertOk();
        $lines = $this->getJson($statement)->json('data.rows');
        $this->assertSame(['Gift Card Given Back', 'GC-00001', '60.00', '335.50'], [$lines[3]['type'], $lines[3]['number'], $lines[3]['debit'], $lines[3]['balance']]);
        $this->assertSame('335.50', $lines[1]['outstanding']);
        $this->assertSame(['0.00', '335.50', 'Unpaid'], [$this->getJson($outstanding)->json('data.rows.0.gift_cards'), $this->getJson($outstanding)->json('data.rows.0.outstanding'), $this->getJson($outstanding)->json('data.rows.0.payment_status')]);
    }

    /** A gift card issued for $value - its id and the code given this once. */
    private function card(string $value, array $more = []): array
    {
        $issued = $this->postJson('/api/v1/loyalty/gift-cards', ['value' => $value, 'status' => 'active', ...$more])->assertCreated();

        return [$issued->json('data.id'), $issued->json('data.code')];
    }

    private function payBy(int $invoice, string $code, string $amount): TestResponse
    {
        return $this->postJson("/api/v1/sales/invoices/{$invoice}/gift-card-payments", ['code' => $code, 'amount' => $amount]);
    }

    /** A member of the business with a role of $permissions, at every location. */
    private function member(array $permissions): User
    {
        $user = User::factory()->create(['first_name' => 'Rafi', 'last_name' => 'Ahmed']);
        $role = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => $permissions]);
        $this->business->members()->create(['user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);

        return $user;
    }
}
