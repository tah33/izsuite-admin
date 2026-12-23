<?php

namespace Tests\Feature;

use App\Models\User\Contact;
use App\Models\User\User;
use App\Models\User\Workspace;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\MakesSalesDocuments;
use Tests\Concerns\OffersExpensesLite;
use Tests\Concerns\OffersPurchasesLite;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsInMembers;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * The three actions that have a permission of their own (Doc 09 section 11,
 * Doc 10 section 11, Doc 11 sections 7 and 11): recording an exact duplicate
 * purchase or expense, changing a transaction's exchange rate, and changing a
 * line's tax. The business takes USD, and EUR at 1.10 since the start of the
 * year; its chair has VAT, and its default tax is a reduced one.
 */
class TransactionOverridesTest extends TestCase
{
    use MakesSalesDocuments;
    use OffersExpensesLite;
    use OffersPurchasesLite;
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsInMembers;
    use SignsIntoBusinesses;

    private User $user;

    private Workspace $business;

    private Contact $supplier;

    private int $reduced;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->offerSalesLite();
        $this->offerPurchasesLite();
        $this->offerExpensesLite();

        $this->user = $this->signIn();
        $this->travelTo(Carbon::parse('2026-10-28 10:00:00', 'UTC'));
        $this->setUpSales();

        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['additional_currencies' => ['EUR', 'GBP']])->save();
        $this->business->exchangeRates()->create(['currency' => 'EUR', 'base_currency' => 'USD', 'rate' => '1.10', 'effective_date' => '2026-01-01']);
        $this->vat->forceFill(['for_purchases' => true, 'for_expenses' => true])->save();

        $this->reduced  = $this->business->taxRates()->create(['name' => 'Reduced', 'code' => 'VAT5', 'rate' => '5', 'treatment' => 'standard', 'for_sales' => true, 'for_purchases' => true, 'for_expenses' => true, 'effective_from' => '2026-01-01'])->id;
        $this->business->taxRates()->whereKey($this->reduced)->update(['default_for_sales' => true, 'default_for_purchases' => true, 'default_for_expenses' => true]);
        $this->supplier = $this->business->contacts()->create(['contact_type' => 'business', 'role' => 'supplier', 'name' => 'Karim Stores']);
    }

    /** What the base invoice's two lines start with: the chair's own tax, and the default for the delivery. */
    private function lines(?int $chairTax = null, ?int $deliveryTax = null): array
    {
        return [
            ['item_id' => $this->chair->id, 'name' => 'Office Chair', 'quantity' => '2', 'unit_price' => '150.00', 'tax_rate_id' => $chairTax ?? $this->vat->id],
            ['name' => 'Delivery', 'quantity' => '1', 'unit_price' => '25.00', 'tax_rate_id' => $deliveryTax ?? $this->reduced],
        ];
    }

    private function purchase(array $fields = []): array
    {
        return [
            'contact_id' => $this->supplier->id, 'document_date' => '2026-10-28', 'currency' => 'USD', 'supplier_invoice_number' => 'KS-1', 'supplier_invoice_date' => '2026-10-27',
            'lines'      => [['name' => 'Paper', 'quantity' => '1', 'unit_price' => '50.00', 'tax_rate_id' => $this->reduced]], ...$fields,
        ];
    }

    private function expense(array $fields = []): array
    {
        return [
            'contact_id' => $this->supplier->id, 'document_date' => '2026-10-28', 'currency' => 'USD', 'receipt_number' => 'R-1',
            'lines'      => [['expense_category_id' => $this->business->expenseCategories()->firstOrCreate(['name' => 'Rent'])->id, 'quantity' => '1', 'unit_price' => '50.00', 'tax_rate_id' => $this->reduced]], ...$fields,
        ];
    }

    public function test_an_exact_duplicate_is_recorded_only_by_someone_who_may_and_with_a_reason(): void
    {
        foreach (['purchases' => $this->purchase(), 'expenses' => $this->expense()] as $kind => $payload) {
            $draft = fn () => $this->postJson("/api/v1/{$kind}", $payload)->assertCreated()->json('data.id');

            $this->asMember(["{$kind}.{$kind}.create", "{$kind}.{$kind}.record"]);
            $this->postJson("/api/v1/{$kind}/{$draft()}/record")->assertOk();

            // Without the permission: refused, whatever the reason.
            $second = $draft();
            $this->postJson("/api/v1/{$kind}/{$second}/record", ['reason' => 'Two deliveries'])
                ->assertStatus(409)
                ->assertJsonPath('message', fn (string $message) => str_ends_with($message, 'Only someone who may record exact duplicates can record this one too.'));

            // With it: with a reason.
            $this->asMember(["{$kind}.{$kind}.duplicate"]);
            $this->postJson("/api/v1/{$kind}/{$second}/record")->assertUnprocessable()->assertJsonValidationErrors('duplicate_reason');
            $this->postJson("/api/v1/{$kind}/{$second}/record", ['reason' => 'Two deliveries'])->assertOk()->assertJsonPath('data.duplicate_reason', 'Two deliveries');
        }
    }

    public function test_another_exchange_rate_than_the_business_s_needs_the_permission(): void
    {
        $sale = fn (string $rate, string $currency = 'EUR') => $this->postJson('/api/v1/sales/invoices', $this->invoice(['currency' => $currency, 'exchange_rate' => $rate, 'lines' => $this->lines()]));

        $this->asMember(['sales.invoices.create', 'purchases.purchases.create', 'expenses.expenses.create']);
        $this->getJson('/api/v1/sales/invoices/defaults?currency=EUR')->assertOk()->assertJsonPath('data.rate_by_hand', false)->assertJsonPath('data.taxes_by_hand', false);

        $sale('1.10')->assertCreated()->assertJsonPath('data.exchange_rate_source', 'business');
        $sale('1.25')->assertUnprocessable()->assertJsonPath('errors.exchange_rate.0', "Your business's rate for EUR on this date is 1.1. Only someone who may change exchange rates sets another one.");
        $this->postJson('/api/v1/purchases', $this->purchase(['currency' => 'EUR', 'exchange_rate' => '1.25']))->assertUnprocessable()->assertJsonValidationErrors('exchange_rate');
        $this->postJson('/api/v1/expenses', $this->expense(['currency' => 'EUR', 'exchange_rate' => '1.25']))->assertUnprocessable()->assertJsonValidationErrors('exchange_rate');

        // The business has no rate for pounds: the one typed is the first.
        $sale('1.30', 'GBP')->assertCreated();

        $this->asMember(['sales.invoices.create', 'sales.invoices.edit', 'transactions.rate']);
        $this->getJson('/api/v1/sales/invoices/defaults')->assertJsonPath('data.rate_by_hand', true);
        $id = $sale('1.25')->assertCreated()->json('data.id');

        // The draft keeps the rate it was given when someone without the permission changes the rest of it.
        $this->asMember(['sales.invoices.create', 'sales.invoices.edit']);
        $change = fn (string $rate) => $this->putJson("/api/v1/sales/invoices/{$id}", $this->invoice(['currency' => 'EUR', 'exchange_rate' => $rate, 'notes' => 'Thank you.', 'lines' => $this->lines()]));
        $change('1.25')->assertOk();
        $change('1.10')->assertOk();
        $change('1.25')->assertUnprocessable()->assertJsonValidationErrors('exchange_rate');
    }

    public function test_another_tax_than_a_line_starts_with_needs_the_permission(): void
    {
        $sale = fn (array $lines) => $this->postJson('/api/v1/sales/invoices', $this->invoice(['lines' => $lines]));

        $this->asMember(['sales.invoices.create', 'sales.invoices.edit', 'purchases.purchases.create', 'expenses.expenses.create']);
        $sale($this->lines())->assertCreated();
        $sale($this->lines(deliveryTax: $this->vat->id))->assertUnprocessable()
            ->assertJsonPath('errors', ['lines.1.tax_rate_id' => ['This line takes Reduced. Only someone who may change taxes on lines chooses another one.']]);
        $sale([[...$this->lines()[0], 'tax_rate_id' => null]])->assertUnprocessable()->assertJsonValidationErrors('lines.0.tax_rate_id');
        $this->postJson('/api/v1/purchases', $this->purchase())->assertCreated();
        $this->postJson('/api/v1/purchases', $this->purchase(['lines' => [['name' => 'Paper', 'quantity' => '1', 'unit_price' => '50.00', 'tax_rate_id' => $this->vat->id]]]))->assertUnprocessable()->assertJsonValidationErrors('lines.0.tax_rate_id');
        $this->postJson('/api/v1/expenses', $this->expense())->assertCreated();
        $this->postJson('/api/v1/expenses', $this->expense(['lines' => [[...$this->expense()['lines'][0], 'tax_rate_id' => null]]]))->assertUnprocessable()->assertJsonValidationErrors('lines.0.tax_rate_id');

        // An expense category's own tax comes before the default.
        $rent = $this->business->expenseCategories()->firstWhere('name', 'Rent');
        $rent->update(['tax_rate_id' => $this->vat->id]);
        $this->postJson('/api/v1/expenses', $this->expense())->assertUnprocessable();
        $this->postJson('/api/v1/expenses', $this->expense(['receipt_number' => 'R-2', 'lines' => [[...$this->expense()['lines'][0], 'tax_rate_id' => $this->vat->id]]]))->assertCreated();

        // A customer's own treatment comes before the item's: exempt, and no rate of it - so no tax.
        $this->customer->update(['tax_treatment' => 'exempt']);
        $sale($this->lines())->assertUnprocessable();
        $sale(array_map(fn (array $line) => [...$line, 'tax_rate_id' => null], $this->lines()))->assertCreated();
        $this->customer->update(['tax_treatment' => null]);

        // With the permission any of the business's taxes; the draft keeps it when someone without it changes the rest.
        $this->asMember(['sales.invoices.create', 'transactions.tax']);
        $id = $sale($this->lines(deliveryTax: $this->vat->id))->assertCreated()->json('data.id');

        $this->asMember(['sales.invoices.edit', 'sales.invoices.create']);
        $this->putJson("/api/v1/sales/invoices/{$id}", $this->invoice(['notes' => 'Thank you.', 'lines' => $this->lines(deliveryTax: $this->vat->id)]))->assertOk();
        $this->putJson("/api/v1/sales/invoices/{$id}", $this->invoice(['lines' => $this->lines($this->reduced)]))->assertUnprocessable()->assertJsonValidationErrors('lines.0.tax_rate_id');

        // With taxes off there is nothing to check.
        $this->business->forceFill(['tax_mode' => 'disabled'])->save();
        $sale($this->lines())->assertCreated();
    }

    public function test_an_invoice_made_from_a_quotation_keeps_its_rate_and_taxes(): void
    {
        $this->asMember(['sales.quotations.create', 'sales.quotations.edit', 'sales.quotations.send', 'sales.invoices.create', 'transactions.rate', 'transactions.tax']);
        $lines = $this->lines($this->reduced, $this->vat->id);
        $offer = $this->postJson('/api/v1/sales/quotations', $this->quotation(['currency' => 'EUR', 'exchange_rate' => '1.25', 'lines' => $lines]))->assertCreated()->json('data.id');
        $this->postJson("/api/v1/sales/quotations/{$offer}/send")->assertOk();
        $this->postJson("/api/v1/sales/quotations/{$offer}/accept")->assertOk();

        $this->asMember(['sales.quotations.view', 'sales.invoices.create', 'sales.invoices.edit']);
        $invoice = $this->postJson("/api/v1/sales/quotations/{$offer}/convert", ['to' => 'invoice'])->assertCreated()->json('data.id');
        $this->putJson("/api/v1/sales/invoices/{$invoice}", $this->invoice(['currency' => 'EUR', 'exchange_rate' => '1.25', 'notes' => 'Thank you.', 'lines' => $lines]))->assertOk();
    }

    public function test_roles_that_could_do_them_keep_doing_them(): void
    {
        $roles = [
            'buyer'  => ['purchases.purchases.view', 'purchases.purchases.edit', 'purchases.purchases.record'],
            'seller' => ['sales.quotations.view', 'sales.quotations.create'],
            'reader' => ['purchases.purchases.view', 'sales.invoices.view'],
        ];
        $made = array_map(fn (array $permissions) => $this->business->roles()->create(['name' => 'Role '.count($permissions).$permissions[0].end($permissions), 'permissions' => $permissions]), $roles);

        $migration = require database_path('migrations/2025_01_01_000338_add_override_permissions_to_roles.php');
        $migration->up();

        $this->assertSame([...$roles['buyer'], 'purchases.purchases.duplicate', 'transactions.rate', 'transactions.tax'], $made['buyer']->refresh()->permissions);
        $this->assertSame([...$roles['seller'], 'transactions.rate', 'transactions.tax'], $made['seller']->refresh()->permissions);
        $this->assertSame($roles['reader'], $made['reader']->refresh()->permissions);

        $migration->down();
        $this->assertSame($roles['buyer'], $made['buyer']->refresh()->permissions);
    }
}
