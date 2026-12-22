<?php

namespace Tests\Feature;

use App\Enums\SalesDocumentStatus;
use App\Models\Admin\Currency;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\AccountTransaction;
use App\Models\User\Contact;
use App\Models\User\Item;
use App\Models\User\Location;
use App\Models\User\PaymentAccount;
use App\Models\User\PosOrder;
use App\Models\User\PosOrderPayment;
use App\Models\User\SalesDocument;
use App\Models\User\SalesPayment;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use App\Support\Permissions;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 18 Phase D2: pending payments (section 18.16) - at Front Counter (R1)
 * in Dhaka, taking Cash into the Shop Till and Card into City Bank, a card
 * payment waiting to be confirmed. Until it is, its sale is none (18.10):
 * payment pending, listed and counted nowhere, no payment recorded. Confirmed
 * - once, by whoever may - the sale is completed; declined, it waits for
 * another payment; cancelled, it gives back all it took.
 *
 * Two teas at 3.50 and a mug at 8.00: 15.00. Thursday 19 November 2026.
 */
class PosPendingPaymentsTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const ORDERS = '/api/v1/pos/orders';

    private const REGISTERS = '/api/v1/pos/registers';

    private User $user;

    private Workspace $business;

    private Location $dhaka;

    private Contact $walkIn;

    private Item $tea;

    private Item $mug;

    private PaymentAccount $till;

    private PaymentAccount $bank;

    private int $cash;

    private int $card;

    private int $session;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Currency::firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'is_default' => true, 'is_active' => true]);

        $this->offerSalesLite();
        Application::create(['app_key' => 'pos', 'name' => 'Point of Sale', 'family_key' => 'pos', 'edition' => 'full', 'category_id' => Application::sole()->category_id, 'sort_order' => 30, 'is_active' => true, 'status' => 'available'])
            ->packages()->attach(Package::pluck('id'));

        $this->travelTo(Carbon::parse('2026-11-19 10:00:00', 'UTC'));
        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD', 'tax_mode' => 'later'])->save();
        $this->dhaka = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK']);
        $this->till  = $this->business->paymentAccounts()->create(['type' => 'cash', 'name' => 'Shop Till', 'currency' => 'USD']);
        $this->bank  = $this->business->paymentAccounts()->create(['type' => 'bank', 'name' => 'City Bank', 'currency' => 'USD']);

        $this->postJson('/api/v1/apps/pos/activate')->assertOk();
        $this->cash = (int) $this->getJson(self::REGISTERS.'/options')->assertOk()->json('data.payment_methods.0.id');
        $this->card = (int) $this->postJson('/api/v1/business-settings/pos/payment-methods', [
            'name' => 'Card', 'type' => 'card', 'payment_account_id' => $this->bank->id, 'needs_reference' => true, 'confirms_later' => true,
        ])->assertCreated()->assertJsonPath('data.confirms_later', true)->json('data.id');

        $this->walkIn = $this->business->contacts()->create(['contact_type' => 'individual', 'role' => 'customer', 'name' => 'Walk-in Customer']);
        $this->business->posSetting()->firstOrFail()->update(['walk_in_contact_id' => $this->walkIn->id]);

        $this->tea = $this->business->items()->create(['type' => 'physical', 'usage' => 'both', 'name' => 'Black Tea', 'unit' => 'Piece', 'sale_price' => '3.50']);
        $this->mug = $this->business->items()->create(['type' => 'physical', 'usage' => 'both', 'name' => 'Mug', 'unit' => 'Piece', 'sale_price' => '8.00']);

        $register = $this->postJson(self::REGISTERS, [
            'name' => 'Front Counter', 'code' => 'R1', 'location_id' => $this->dhaka->id, 'currency' => 'USD', 'payment_method_ids' => [$this->cash, $this->card], 'cashier_ids' => [$this->user->id],
        ])->assertCreated()->json('data');
        $this->session = $this->postJson('/api/v1/pos/sessions', ['pos_register_id' => $register['id'], 'opening_float' => '50'])->assertCreated()->json('data.id');
    }

    /** Two teas and a mug, 15.00, paid by $payments. */
    private function sell(array $payments): TestResponse
    {
        return $this->postJson(self::ORDERS, [
            'contact_id' => $this->walkIn->id,
            'lines'      => [['item_id' => $this->tea->id, 'quantity' => '2'], ['item_id' => $this->mug->id, 'quantity' => '1']],
            'total'      => '15.00',
            'payments'   => $payments,
        ]);
    }

    private function balanceOf(PaymentAccount $account): string
    {
        return number_format((float) AccountTransaction::where('payment_account_id', $account->id)->where('status', 'completed')->sum('amount'), 2, '.', '');
    }

    private function totals(): array
    {
        return $this->getJson("/api/v1/pos/sessions/{$this->session}")->assertOk()->json('data.totals');
    }

    private function member(array $permissions): User
    {
        $user = User::factory()->create();
        $role = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => Permissions::expand($permissions)]);
        $this->business->members()->create(['user_id' => $user->id, 'name' => $user->name, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);

        return $user;
    }

    /** Each payment of $id's sale: its method and where it stands. */
    private function paymentsOf(int $id): array
    {
        return PosOrderPayment::where('pos_order_id', $id)->orderBy('id')->get()->map(fn (PosOrderPayment $payment) => [$payment->method_name, $payment->status])->all();
    }

    public function test_a_sale_waits_for_its_card_payment_and_is_a_sale_once_it_is_confirmed(): void
    {
        $id = $this->sell([['method_id' => $this->card, 'amount' => '10.00', 'reference' => 'AUTH-1'], ['method_id' => $this->cash, 'amount' => '5.00']])->assertCreated()
            ->assertJsonPath('message', 'Sale R1-00001 waits for its payment to be confirmed.')
            ->assertJsonPath('data.status', 'payment_pending')
            ->assertJsonPath('data.payments', [['method' => 'Card', 'amount' => '10.00', 'pending' => true], ['method' => 'Cash', 'amount' => '5.00', 'pending' => false]])->json('data.id');

        // No sale yet: its invoice waits, no payment is recorded and no account holds any of it - the cash is in the drawer.
        $invoice = SalesDocument::where('number', 'R1-00001')->sole();
        $this->assertSame([SalesDocumentStatus::PaymentPending, null, '15.00'], [$invoice->status, $invoice->issued_at, (string) $invoice->balance_due]);
        $this->assertSame([0, '0.00', '0.00'], [SalesPayment::count(), $this->balanceOf($this->till), $this->balanceOf($this->bank)]);
        $totals = $this->totals();
        $this->assertSame([0, '0.00', 1, '15.00'], [$totals['sales_count'], $totals['sales_total'], $totals['waiting_count'], $totals['waiting_total']]);
        $this->assertSame([[['method' => 'Cash', 'amount' => '5.00']], '10.00', '5.00', '55.00'], [$totals['payments'], $totals['pending'], $totals['cash_sales'], $totals['expected_cash']]);
        $this->getJson('/api/v1/pos/sell')->assertOk()->assertJsonPath('data.pending_count', 1)->assertJsonPath('data.last_order', null);
        Http::preventStrayRequests();
        Http::fake(['*/forms/chromium/convert/html' => Http::response('%PDF-1.7 fake', 200, ['Content-Type' => 'application/pdf'])]);
        $this->get("/api/v1/pos/sessions/{$this->session}/x-report", ['Accept' => 'application/json'])->assertOk();
        /** @var Request $request */
        [$request] = Http::recorded()->last();
        $this->assertMatchesRegularExpression('#Waiting for payment, not in sales \(1\)</td><td class="num">\$15\.00#', (string) collect($request->data())->firstWhere('filename', 'index.html')['contents']);
        $this->assertSame(1, ActivityLog::where('description', 'Took R1-00001 at the register "Front Counter" (R1) to Walk-in Customer, for USD 15.00: Card 10.00 (pending), Cash 5.00 - completed once its payment is confirmed')->count());

        // Listed nowhere but on the Point of Sale's pages, and nothing is done with it: no receipt, no invoice, no return.
        $this->assertSame([], $this->getJson('/api/v1/documents')->assertOk()->json('data'));
        $this->assertSame([], $this->getJson('/api/v1/sales/invoices')->assertOk()->json('data'));
        $this->assertStringNotContainsString('R1-00001', (string) $this->getJson('/api/v1/dashboard')->assertOk()->getContent());
        $this->getJson("/api/v1/sales/invoices/{$invoice->id}")->assertOk()->assertJsonPath('data.status', 'payment_pending')->assertJsonPath('data.actions', [])->assertJsonPath('data.delivery', []);
        $this->getJson(self::ORDERS.'?status=payment_pending')->assertOk()->assertJsonPath('data.0.status', 'payment_pending')->assertJsonPath('data.0.invoice', null);
        $this->getJson(self::ORDERS.'?status=completed')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/pos/overview')->assertOk()->assertJsonPath('data.sales.count', 0);
        $this->getJson(self::ORDERS."/{$id}/receipt")->assertConflict()->assertJsonPath('message', 'R1-00001 waits for its payment to be confirmed: its receipt and invoice are made once it is.');
        $this->getJson('/api/v1/pos/returns/lookup?receipt=R1-00001')->assertNotFound();

        $waiting = $this->getJson("/api/v1/pos/sessions/{$this->session}/pending-payments")->assertOk()->json('data');
        $this->assertSame([['R1-00001', 'Walk-in Customer', '15.00', 'USD', true, '0.00']], array_map(fn (array $row) => [$row['number'], $row['customer'], $row['total'], $row['currency'], $row['waiting'], $row['to_pay']], $waiting));
        $this->assertSame([['Card', '10.00', 'AUTH-1', 'pending'], ['Cash', '5.00', null, 'completed']], array_map(fn (array $row) => [$row['method'], $row['amount'], $row['reference'], $row['status']], $waiting[0]['payments']));

        // Confirmed the next day: a sale of that day, both its payments recorded, each into its account - once.
        $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'UTC'));
        $this->postJson("/api/v1/pos/order-payments/{$waiting[0]['payments'][0]['id']}/confirm")->assertOk()
            ->assertJsonPath('message', 'The Card payment for R1-00001 is confirmed. The sale is completed.')
            ->assertJsonPath('data.status', 'completed');

        $invoice = $invoice->fresh();
        $this->assertSame([SalesDocumentStatus::Issued, '2026-11-20', '2026-11-20', 'paid', '0.00'], [$invoice->status, substr((string) $invoice->document_date, 0, 10), substr((string) $invoice->due_date, 0, 10), $invoice->payment_status, (string) $invoice->balance_due]);
        $this->assertSame('2026-11-20 09:00:00', $invoice->issued_at->toDateTimeString());
        $this->assertSame([['RCT-00001', 'card', 'AUTH-1', '10.00', '2026-11-20', '5.00'], ['RCT-00002', 'cash', null, '5.00', '2026-11-20', '0.00']],
            SalesPayment::orderBy('id')->get()->map(fn (SalesPayment $paid) => [$paid->number, $paid->method, $paid->reference, (string) $paid->amount, $paid->payment_date, (string) $paid->balance_after])->all());
        $this->assertSame(['5.00', '10.00'], [$this->balanceOf($this->till), $this->balanceOf($this->bank)]);
        $this->assertSame([PosOrder::COMPLETED, '2026-11-20 09:00:00'], [PosOrder::find($id)->status, PosOrder::find($id)->completed_at->toDateTimeString()]);

        $totals = $this->totals();
        $this->assertSame([1, '15.00', 0, '0.00', '0.00', '55.00'], [$totals['sales_count'], $totals['sales_total'], $totals['waiting_count'], $totals['waiting_total'], $totals['pending'], $totals['expected_cash']]);
        $this->assertSame([['method' => 'Card', 'amount' => '10.00'], ['method' => 'Cash', 'amount' => '5.00']], $totals['payments']);
        $this->assertSame(1, ActivityLog::where('description', 'Confirmed the Card payment of USD 10.00 for R1-00001: the sale is completed')->count());
        $this->getJson('/api/v1/sales/invoices')->assertOk()->assertJsonPath('data.0.number', 'R1-00001')->assertJsonCount(1, 'data');

        $this->postJson("/api/v1/pos/order-payments/{$waiting[0]['payments'][0]['id']}/confirm")->assertConflict()->assertJsonPath('message', 'This Card payment was confirmed already.');
        $this->postJson(self::ORDERS."/{$id}/cancel", ['reason' => 'Too late'])->assertConflict()->assertJsonPath('message', 'R1-00001 is completed: it is returned, not cancelled.');
        $this->assertSame([], $this->getJson("/api/v1/pos/sessions/{$this->session}/pending-payments")->assertOk()->json('data'));
    }

    public function test_a_declined_payment_leaves_the_sale_waiting_for_another(): void
    {
        $order   = $this->sell([['method_id' => $this->card, 'amount' => '15.00', 'reference' => 'AUTH-2']])->assertCreated()->json('data.id');
        $payment = PosOrderPayment::sole()->id;
        $pay     = fn (array $rows) => $this->postJson(self::ORDERS."/{$order}/payments", ['payments' => $rows]);

        $pay([['method_id' => $this->cash, 'amount' => '15.00']])->assertConflict()->assertJsonPath('message', 'R1-00001 has nothing left to pay: it waits for its payment to be confirmed.');
        $this->postJson("/api/v1/pos/order-payments/{$payment}/decline", [])->assertUnprocessable()->assertJsonPath('errors.reason.0', 'Say why it is declined.');
        $this->postJson("/api/v1/pos/order-payments/{$payment}/decline", ['reason' => 'The bank refused it'])->assertOk()
            ->assertJsonPath('message', 'The Card payment for R1-00001 is declined: take another payment for it, or cancel the sale.')
            ->assertJsonPath('data.status', 'declined');

        // No sale still, owing all of it.
        $this->assertSame([SalesDocumentStatus::PaymentPending, 0], [SalesDocument::where('number', 'R1-00001')->sole()->status, SalesPayment::count()]);
        $this->getJson("/api/v1/pos/sessions/{$this->session}/pending-payments")->assertOk()->assertJsonPath('data.0.to_pay', '15.00')->assertJsonPath('data.0.payments.0.decline_reason', 'The bank refused it');
        $this->postJson("/api/v1/pos/order-payments/{$payment}/confirm")->assertConflict()->assertJsonPath('message', 'This Card payment was declined.');

        // Another is exactly what is left - by a method that waits, it waits again; in cash, the sale is completed.
        $pay([])->assertUnprocessable()->assertJsonPath('errors.payments.0', 'Choose how it is paid.');
        $pay([['method_id' => $this->cash, 'amount' => '14.00']])->assertUnprocessable()->assertJsonPath('errors.payments.0', 'USD 1.00 is still to pay.');
        $pay([['method_id' => $this->card, 'amount' => '10.00', 'reference' => 'AUTH-3'], ['method_id' => $this->cash, 'amount' => '5.00']])->assertOk()->assertJsonPath('message', 'The payment for R1-00001 waits to be confirmed.');
        $this->postJson('/api/v1/pos/order-payments/'.PosOrderPayment::where('reference', 'AUTH-3')->sole()->id.'/decline', ['reason' => 'Refused again'])->assertOk();
        $pay([['method_id' => $this->cash, 'amount' => '10.00', 'tendered' => '20.00']])->assertOk()
            ->assertJsonPath('message', 'Sale R1-00001 completed.')
            ->assertJsonPath('data.change', '10.00')
            ->assertJsonPath('data.payments', [['method' => 'Cash', 'amount' => '5.00', 'pending' => false], ['method' => 'Cash', 'amount' => '10.00', 'pending' => false]]);

        $this->assertSame([['Card', 'declined'], ['Card', 'declined'], ['Cash', 'completed'], ['Cash', 'completed']], $this->paymentsOf($order));
        $this->assertSame(['paid', '15.00', '0.00'], [SalesDocument::where('number', 'R1-00001')->sole()->payment_status, $this->balanceOf($this->till), $this->balanceOf($this->bank)]);
        $this->assertSame([1, '15.00', '15.00'], [$this->totals()['sales_count'], $this->totals()['sales_total'], $this->totals()['cash_sales']]);
        $this->assertSame(1, ActivityLog::where('description', 'Took Cash 10.00 for R1-00001: the sale is completed')->count());

        // Its receipt names what paid it, not what was declined.
        Http::preventStrayRequests();
        Http::fake(['*/forms/chromium/convert/html' => Http::response('%PDF-1.7 fake', 200, ['Content-Type' => 'application/pdf'])]);
        $this->get(self::ORDERS."/{$order}/receipt", ['Accept' => 'application/json'])->assertOk();
        /** @var Request $request */
        [$request] = Http::recorded()->last();
        $this->assertStringNotContainsString('AUTH-3', (string) collect($request->data())->firstWhere('filename', 'index.html')['contents']);
        $pay([['method_id' => $this->cash, 'amount' => '1.00']])->assertConflict()->assertJsonPath('message', 'R1-00001 is completed: it takes no more payments here.');
    }

    public function test_a_sale_cancelled_while_it_waits_leaves_nothing_but_its_number(): void
    {
        $rows  = [['method_id' => $this->card, 'amount' => '10.00', 'reference' => 'AUTH-4'], ['method_id' => $this->cash, 'amount' => '5.00']];
        $order = $this->sell($rows)->assertCreated()->json('data.id');

        $this->postJson(self::ORDERS."/{$order}/cancel", [])->assertUnprocessable()->assertJsonPath('errors.reason.0', 'Say why it is cancelled.');
        $this->postJson(self::ORDERS."/{$order}/cancel", ['reason' => 'The customer left'])->assertOk()
            ->assertJsonPath('message', 'Sale R1-00001 is cancelled. Give back Cash USD 5.00.')
            ->assertJsonPath('data.status', 'cancelled');

        $invoice = SalesDocument::where('number', 'R1-00001')->sole();
        $this->assertSame([SalesDocumentStatus::Void, 'Sale R1-00001 was cancelled: The customer left', '0.00'], [$invoice->status, $invoice->status_reason, (string) $invoice->balance_due]);
        $this->assertSame([0, 0, [['Card', 'declined'], ['Cash', 'returned']]], [SalesPayment::count(), AccountTransaction::count(), $this->paymentsOf($order)]);
        $this->assertSame([0, 0, '0.00', '50.00'], [$this->totals()['sales_count'], $this->totals()['waiting_count'], $this->totals()['cash_sales'], $this->totals()['expected_cash']]);
        $this->getJson(self::ORDERS)->assertOk()->assertJsonPath('data.0.status', 'cancelled')->assertJsonPath('data.0.cancel_reason', 'The customer left');
        $this->postJson(self::ORDERS."/{$order}/cancel", ['reason' => 'Again'])->assertConflict()->assertJsonPath('message', 'R1-00001 is cancelled already.');
        $this->getJson(self::ORDERS."/{$order}/receipt")->assertConflict()->assertJsonPath('message', 'R1-00001 was cancelled: it has no receipt or invoice.');

        // Its number is not used again. Its session closed with its cash counted, the next one's is given back from the user's own open session.
        $next = $this->sell($rows)->assertCreated()->assertJsonPath('data.number', 'R1-00002')->json('data.id');
        $this->postJson("/api/v1/pos/sessions/{$this->session}/close", ['counted_cash' => '55.00'])->assertOk()->assertJsonPath('data.status', 'closed');
        $this->postJson(self::ORDERS."/{$next}/cancel", ['reason' => 'It never came'])->assertConflict()
            ->assertJsonPath('message', "R1-00002's cash, USD 5.00, was counted as its session closed: open a session of your own in USD to give it back from.");

        $this->session = $this->postJson('/api/v1/pos/sessions', ['pos_register_id' => PosOrder::find($next)->pos_register_id, 'opening_float' => '20'])->assertCreated()->json('data.id');
        $this->postJson(self::ORDERS."/{$next}/cancel", ['reason' => 'It never came'])->assertOk();
        $this->assertSame(['0.00', '5.00', '15.00'], [$this->totals()['cash_sales'], $this->totals()['cash_refunds'], $this->totals()['expected_cash']]);
        $this->assertSame(0, AccountTransaction::count());
    }

    public function test_a_sale_completed_before_sales_waited_has_its_payment_settled_as_then(): void
    {
        foreach (['AUTH-5', 'AUTH-6'] as $reference) {
            $this->sell([['method_id' => $this->card, 'amount' => '15.00', 'reference' => $reference]])->assertCreated();
        }

        PosOrder::query()->update(['status' => PosOrder::COMPLETED, 'completed_at' => now()]);
        SalesDocument::query()->update(['status' => SalesDocumentStatus::Issued, 'issued_at' => now()]);
        [$first, $second] = PosOrderPayment::orderBy('id')->pluck('id')->all();

        $this->getJson("/api/v1/pos/sessions/{$this->session}/pending-payments")->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.waiting', false);
        $this->postJson("/api/v1/pos/order-payments/{$first}/confirm")->assertOk()->assertJsonPath('message', 'The Card payment for R1-00001 is confirmed.');
        $this->assertSame(['paid', '15.00', '0.00'], [SalesDocument::where('number', 'R1-00001')->sole()->payment_status, $this->balanceOf($this->bank), (string) SalesPayment::sole()->balance_after]);

        $this->postJson("/api/v1/pos/order-payments/{$second}/decline", ['reason' => 'It never came'])->assertOk()->assertJsonPath('message', 'The Card payment for R1-00002 is declined: its invoice still owes it.');
        $this->assertSame(['unpaid', '15.00'], [SalesDocument::where('number', 'R1-00002')->sole()->payment_status, (string) SalesDocument::where('number', 'R1-00002')->sole()->balance_due]);
    }

    public function test_confirming_needs_its_permission_and_cash_never_waits(): void
    {
        $this->sell([['method_id' => $this->card, 'amount' => '15.00', 'reference' => 'AUTH-3']])->assertCreated();
        $id = PosOrderPayment::sole()->id;

        Sanctum::actingAs($this->member(['pos.selling.sell']));
        // Whoever sells sees what waits, to take another payment.
        $this->getJson("/api/v1/pos/sessions/{$this->session}/pending-payments")->assertOk()->assertJsonCount(1, 'data');
        $this->postJson("/api/v1/pos/order-payments/{$id}/confirm")->assertForbidden();
        $this->postJson(self::ORDERS.'/'.PosOrder::sole()->id.'/cancel', ['reason' => 'No'])->assertForbidden();

        Sanctum::actingAs($this->member(['pos.payments.confirm']));
        $this->postJson("/api/v1/pos/order-payments/{$id}/confirm")->assertOk();
        $this->postJson('/api/v1/pos/order-payments/99999/confirm')->assertNotFound()->assertJsonPath('message', 'There is no such payment.');

        Sanctum::actingAs($this->user);
        $this->putJson("/api/v1/business-settings/pos/payment-methods/{$this->cash}", ['name' => 'Cash', 'type' => 'cash', 'payment_account_id' => $this->till->id, 'gives_change' => true, 'confirms_later' => true])
            ->assertUnprocessable()->assertJsonPath('errors.confirms_later.0', 'Cash is in the drawer at once: it does not wait to be confirmed.');
    }
}
