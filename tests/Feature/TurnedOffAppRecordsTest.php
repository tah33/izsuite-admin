<?php

namespace Tests\Feature;

use App\Models\Admin\Currency;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\User\PaymentAccount;
use App\Models\User\User;
use App\Models\User\Workspace;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\MakesSalesDocuments;
use Tests\Concerns\OffersExpensesLite;
use Tests\Concerns\OffersPurchasesLite;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * An app turned off keeps its records to read (Doc 01 section 8, Doc 06
 * section 20): they open from Documents, offering nothing that changes them,
 * and the API refuses any change. Sales Lite reads what the full Sales app
 * made the same way (Doc 16 section 16.2).
 */
class TurnedOffAppRecordsTest extends TestCase
{
    use MakesSalesDocuments;
    use OffersExpensesLite;
    use OffersPurchasesLite;
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private User $user;

    private Workspace $business;

    private PaymentAccount $cash;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Currency::firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'is_default' => true, 'is_active' => true]);
        Http::fake(['*/forms/chromium/convert/html' => Http::response('%PDF-1.7 fake', 200)]);

        $this->offerSalesLite();
        $this->offerPurchasesLite();
        $this->offerExpensesLite();
        $full = Application::create(['app_key' => 'sales', 'name' => 'Sales', 'family_key' => 'sales', 'edition' => 'full', 'category_id' => Application::value('category_id'), 'sort_order' => 30, 'is_active' => true, 'status' => 'available']);
        $full->packages()->attach(Package::pluck('id'));

        $this->travelTo(Carbon::parse('2026-10-28 10:00:00', 'UTC'));
        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->setUpSales();
        $this->cash = $this->account();
    }

    private function turnOff(string $app): void
    {
        $this->postJson("/api/v1/apps/{$app}/deactivate")->assertOk();
    }

    /** The document at $path is read, offers nothing, and its Documents row the same. */
    private function assertOnlyRead(string $path, string $kind, int $id): void
    {
        $record = $this->getJson("/api/v1/{$path}/{$id}")->assertOk()->json('data');
        $this->assertSame([[], []], [$record['actions'], $record['delivery'] ?? []]);

        $row = collect($this->getJson('/api/v1/documents')->assertOk()->json('data'))->firstWhere(fn (array $row) => $row['kind'] === $kind && $row['id'] === $id);
        $this->assertSame([[], []], [$row['actions'], $row['delivery'] ?? []]);
    }

    public function test_sales_turned_off_leaves_its_documents_and_payments_to_read(): void
    {
        $invoice = $this->issuedInvoice();
        $this->pay($invoice, $this->cash, '100.00')->assertCreated();
        $payment = $this->getJson("/api/v1/sales/invoices/{$invoice}")->assertOk()->json('data.payments.0.id');
        $this->assertNotSame([], $this->getJson("/api/v1/sales/invoices/{$invoice}")->json('data.actions'));

        $this->turnOff('sales_lite');

        $this->assertOnlyRead('sales/invoices', 'invoices', $invoice);
        $this->getJson("/api/v1/sales/payments/{$payment}")->assertOk()->assertJsonPath('data.actions', []);
        $this->getJson('/api/v1/sales/invoices')->assertOk()->assertJsonPath('data.0.actions', []);
        $this->get("/api/v1/sales/invoices/{$invoice}/pdf", ['Accept' => 'application/json'])->assertOk();

        $this->postJson("/api/v1/sales/invoices/{$invoice}/void", ['reason' => 'Mistake'])->assertForbidden();
        $this->pay($invoice, $this->cash, '10.00')->assertForbidden();

        // On again, they are worked with as before.
        $this->postJson('/api/v1/apps/sales_lite/activate')->assertOk();
        $this->assertContains('record_payment', $this->getJson("/api/v1/sales/invoices/{$invoice}")->json('data.actions'));
    }

    public function test_purchases_and_expenses_turned_off_leave_theirs_to_read(): void
    {
        $supplier = $this->business->contacts()->create(['contact_type' => 'business', 'role' => 'supplier', 'name' => 'Karim Stores']);
        $lines    = ['document_date' => '2026-10-28', 'currency' => 'USD', 'contact_id' => $supplier->id];
        $purchase = $this->postJson('/api/v1/purchases', [...$lines, 'supplier_invoice_number' => 'KS-1', 'lines' => [['name' => 'Paper', 'quantity' => '1', 'unit_price' => '5.00']]])->assertCreated()->json('data.id');
        $category = $this->business->expenseCategories()->create(['name' => 'Taxi fares'])->id;
        $expense  = $this->postJson('/api/v1/expenses', [...$lines, 'receipt_number' => 'R-1', 'lines' => [['expense_category_id' => $category, 'description' => 'Taxi', 'quantity' => '1', 'unit_price' => '9.00']]])->assertCreated()->json('data.id');

        foreach (['purchases' => $purchase, 'expenses' => $expense] as $family => $id) {
            $this->postJson("/api/v1/{$family}/{$id}/record")->assertOk();
            $this->postJson("/api/v1/{$family}/{$id}/payments", ['payment_date' => '2026-10-28', 'payment_account_id' => $this->cash->id, 'amount' => '2.00', 'method' => 'cash'])->assertCreated();
            $this->turnOff("{$family}_lite");

            $this->assertOnlyRead($family, $family, $id);
            $this->assertSame([], $this->getJson("/api/v1/{$family}/payments")->assertOk()->json('data.0.actions') ?? []);
            $this->postJson("/api/v1/{$family}/{$id}/void", ['reason' => 'Mistake'])->assertForbidden();
        }
    }

    public function test_back_on_sales_lite_what_the_full_app_made_is_only_read(): void
    {
        $lists = ['deliveries', 'returns', 'advances', 'price-lists'];

        // Never on the full app: none of it opens.
        $this->assertFalse($this->getJson('/api/v1/navigation')->assertOk()->json('data.apps.sales.had_full'));
        array_map(fn (string $list) => $this->getJson("/api/v1/sales/{$list}")->assertForbidden(), $lists);

        $this->postJson('/api/v1/apps/sales/activate')->assertOk();
        $order = $this->draft('orders');
        $this->postJson("/api/v1/sales/orders/{$order}/confirm")->assertOk();
        $line     = $this->getJson("/api/v1/sales/orders/{$order}")->json('data.lines.0.id');
        $delivery = $this->postJson("/api/v1/sales/orders/{$order}/deliveries", ['lines' => [['line_id' => $line, 'quantity' => '1']]])->assertCreated()->json('data.id');
        $advance  = $this->postJson('/api/v1/sales/advances', [
            'contact_id' => $this->customer->id, 'payment_date' => '2026-10-28', 'payment_account_id' => $this->cash->id, 'currency' => 'USD', 'amount' => '50.00', 'method' => 'cash',
        ])->assertCreated()->json('data.id');
        $list = $this->postJson('/api/v1/sales/price-lists', ['name' => 'Trade', 'currency' => 'USD', 'is_active' => true, 'lines' => [], 'rules' => []])->json('data.id');

        $this->turnOff('sales');
        $this->assertSame(['lite', 'active', true], array_values(array_intersect_key($this->getJson('/api/v1/navigation')->json('data.apps.sales'), array_flip(['edition', 'status', 'had_full']))));

        array_map(fn (string $list) => $this->getJson("/api/v1/sales/{$list}")->assertOk(), $lists);
        $this->assertOnlyRead('sales/orders', 'orders', $order);
        $this->getJson("/api/v1/sales/deliveries/{$delivery}")->assertOk()->assertJsonPath('data.actions', []);
        $this->getJson("/api/v1/sales/advances/{$advance}")->assertOk()->assertJsonPath('data.actions', []);

        $this->postJson("/api/v1/sales/deliveries/{$delivery}/ready")->assertForbidden();
        $this->postJson("/api/v1/sales/advances/{$advance}/reverse", ['reason' => 'Mistake'])->assertForbidden();

        if ($list) {
            $this->getJson("/api/v1/sales/price-lists/{$list}")->assertOk();
            $this->deleteJson("/api/v1/sales/price-lists/{$list}")->assertForbidden();
        }

        // Sales Lite's own go on as before.
        $this->assertContains('record_payment', $this->getJson('/api/v1/sales/invoices/'.$this->issuedInvoice())->json('data.actions'));

        // The whole of Sales off: all of it still opens.
        $this->turnOff('sales_lite');
        array_map(fn (string $list) => $this->getJson("/api/v1/sales/{$list}")->assertOk(), $lists);
    }
}
