<?php

namespace Tests\Feature;

use App\Jobs\SendDocumentEmail;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\TaxRate;
use App\Models\User\User;
use App\Models\User\Workspace;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\MakesSalesDocuments;
use Tests\Concerns\OffersExpensesLite;
use Tests\Concerns\OffersPurchasesLite;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsInMembers;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * A draft whose tax is no longer in effect (Doc 11 section 10: "Draft
 * transactions request confirmation before recalculation"): it is not issued
 * or recorded as it is, says what its total comes to at the tax in effect
 * now, and is recalculated when asked - once VAT at 15% gave way to VAT at
 * 17.5%, the business's default.
 */
class LapsedTaxesTest extends TestCase
{
    use MakesSalesDocuments;
    use OffersExpensesLite;
    use OffersPurchasesLite;
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsInMembers;
    use SignsIntoBusinesses;

    private const ASKED = 'VAT 15% is no longer in effect on 28 Oct 2026: VAT 17.5% is now. Recalculate the tax first: ';

    private User $user;

    private Workspace $business;

    private Contact $supplier;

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
        $this->supplier = $this->business->contacts()->create(['contact_type' => 'business', 'role' => 'supplier', 'name' => 'Karim Stores']);
        $this->vat->forceFill(['for_purchases' => true, 'for_expenses' => true])->save();
    }

    /** VAT at 15% is switched off - or ends on $last - and VAT at 17.5% is the default in its place. */
    private function replaceVat(?string $last = null): TaxRate
    {
        $this->vat->forceFill($last ? ['effective_to' => $last] : ['is_active' => false])->save();

        $rate = $this->business->taxRates()->create(['name' => 'VAT', 'code' => 'VAT175', 'rate' => '17.5', 'treatment' => 'standard', 'for_sales' => true, 'for_purchases' => true, 'for_expenses' => true, 'effective_from' => '2026-10-01']);
        $rate->forceFill(['default_for_sales' => true, 'default_for_purchases' => true, 'default_for_expenses' => true])->save();

        return $rate;
    }

    private function draftPurchase(): int
    {
        return $this->postJson('/api/v1/purchases', [
            'contact_id' => $this->supplier->id, 'document_date' => '2026-10-28', 'currency' => 'USD', 'supplier_invoice_number' => 'KS-1', 'discount_type' => 'amount', 'discount_value' => '10.00',
            'lines'      => [['name' => 'Paper', 'quantity' => '1', 'unit_price' => '110.00', 'tax_rate_id' => $this->vat->id]],
        ])->assertCreated()->assertJsonPath('data.grand_total', '115.00')->json('data.id');
    }

    private function draftExpense(): int
    {
        return $this->postJson('/api/v1/expenses', [
            'contact_id' => $this->supplier->id, 'document_date' => '2026-10-28', 'currency' => 'USD', 'receipt_number' => 'R-1',
            'lines'      => [['expense_category_id' => $this->business->expenseCategories()->firstOrCreate(['name' => 'Rent'])->id, 'quantity' => '2', 'unit_price' => '50.00', 'tax_rate_id' => $this->vat->id]],
        ])->assertCreated()->assertJsonPath('data.grand_total', '115.00')->json('data.id');
    }

    public function test_an_invoice_says_what_it_comes_to_and_is_recalculated_when_asked(): void
    {
        $id   = $this->draft('invoices');
        $line = $this->lineOf($id, 0);
        $rate = $this->replaceVat();

        $this->postJson("/api/v1/sales/invoices/{$id}/issue")
            ->assertUnprocessable()
            ->assertJsonPath('errors.taxes.0', self::ASKED.'the total goes from USD 335.50 to USD 342.25.');
        // Asked only: the draft is as it was.
        $this->getJson("/api/v1/sales/invoices/{$id}")->assertJsonPath('data.status', 'draft')->assertJsonPath('data.grand_total', '335.50')->assertJsonPath('data.lines.0.tax_rate_id', $this->vat->id);

        // Only the chairs had that tax: the delivery still has none.
        $this->postJson("/api/v1/sales/invoices/{$id}/retax")
            ->assertOk()
            ->assertJsonPath('message', 'Tax recalculated.')
            ->assertJsonPath('data.grand_total', '342.25')
            ->assertJsonPath('data.tax_total', '47.25')
            ->assertJsonPath('data.lines.0.id', $line)
            ->assertJsonPath('data.lines.0.tax_rate_id', $rate->id)
            ->assertJsonPath('data.lines.0.discount_value', fn (string $value) => bccomp($value, '10', 4) === 0)
            ->assertJsonPath('data.lines.1.tax_rate_id', null);
        $this->assertSame('Recalculated the tax of draft invoice for "Uddin Traders": VAT 15% gave way to VAT 17.5%', ActivityLog::latest('id')->value('description'));

        $this->postJson("/api/v1/sales/invoices/{$id}/issue")->assertOk()->assertJsonPath('data.balance_due', '342.25');
        $this->postJson("/api/v1/sales/invoices/{$id}/retax")->assertConflict()->assertJsonPath('message', 'Only a document that can still be changed has its tax recalculated.');
    }

    public function test_the_date_decides_and_taxes_in_effect_are_left_alone(): void
    {
        // Ended the day before: the invoice of the 28th has lapsed, one of the 20th has not.
        $late  = $this->draft('invoices');
        $early = $this->draft('invoices', ['document_date' => '2026-10-20']);
        $this->replaceVat(last: '2026-10-27');

        $this->postJson("/api/v1/sales/invoices/{$late}/issue")->assertUnprocessable()->assertJsonValidationErrors('taxes');

        $this->postJson("/api/v1/sales/invoices/{$early}/retax")->assertOk()->assertJsonPath('data.grand_total', '335.50');
        $this->assertFalse(ActivityLog::where('description', 'like', 'Recalculated%')->exists());
        $this->postJson("/api/v1/sales/invoices/{$early}/issue")->assertOk();
    }

    public function test_a_tax_nothing_takes_the_place_of_is_chosen_by_hand(): void
    {
        $id = $this->draft('invoices');
        $this->vat->update(['is_active' => false]);

        foreach (['issue', 'retax'] as $action) {
            $this->postJson("/api/v1/sales/invoices/{$id}/{$action}")
                ->assertConflict()
                ->assertJsonPath('message', 'VAT 15% on "Office Chair" is no longer in effect on 28 Oct 2026, and no other tax takes its place. Edit it and choose its tax first.');
        }
    }

    public function test_a_quotation_sent_before_becomes_a_new_revision(): void
    {
        $id = $this->draft('quotations');
        $this->postJson("/api/v1/sales/quotations/{$id}/send")->assertOk();
        $this->replaceVat();

        $this->postJson("/api/v1/sales/quotations/{$id}/send")->assertUnprocessable()->assertJsonValidationErrors('taxes');
        $this->postJson("/api/v1/sales/quotations/{$id}/retax")->assertOk()->assertJsonPath('data.status', 'sent')->assertJsonPath('data.revision', 1)->assertJsonPath('data.grand_total', '342.25');
        $this->getJson("/api/v1/sales/quotations/{$id}/revisions/0")->assertOk()->assertJsonPath('data.snapshot.grand_total', '335.50');
        $this->postJson("/api/v1/sales/quotations/{$id}/send")->assertOk();
    }

    /** An e-mail numbers a draft quotation, so it asks too - and goes, with the new amount, once it is recalculated. */
    public function test_a_draft_quotation_is_emailed_once_it_is_recalculated(): void
    {
        Queue::fake([SendDocumentEmail::class]);

        $id    = $this->draft('quotations');
        $email = fn () => [...$this->getJson("/api/v1/sales/quotations/{$id}/email-draft")->assertOk()->json('data'), 'to' => 'accounts@uddin.test'];
        $this->replaceVat();

        $this->postJson("/api/v1/sales/quotations/{$id}/email", $email())
            ->assertUnprocessable()
            ->assertJsonPath('errors.taxes.0', self::ASKED.'the total goes from USD 335.50 to USD 342.25.');
        Queue::assertNothingPushed();
        $this->getJson("/api/v1/sales/quotations/{$id}")->assertJsonPath('data.status', 'draft')->assertJsonPath('data.emails', []);

        $this->postJson("/api/v1/sales/quotations/{$id}/retax")->assertOk();
        $this->assertStringContainsString('342.25', $email()['body']);
        $this->postJson("/api/v1/sales/quotations/{$id}/email", $email())->assertOk()->assertJsonPath('data.status', 'sent')->assertJsonPath('data.grand_total', '342.25');
        Queue::assertPushed(SendDocumentEmail::class, 1);
    }

    public function test_purchases_and_expenses_ask_too(): void
    {
        $drafts = ['purchases' => $this->draftPurchase(), 'expenses' => $this->draftExpense()];
        $rate   = $this->replaceVat();

        foreach ($drafts as $kind => $id) {
            $this->postJson("/api/v1/{$kind}/{$id}/record")
                ->assertUnprocessable()
                ->assertJsonPath('errors.taxes.0', self::ASKED.'the total goes from USD 115.00 to USD 117.50.');

            $this->postJson("/api/v1/{$kind}/{$id}/retax")
                ->assertOk()
                ->assertJsonPath('message', 'Tax recalculated.')
                ->assertJsonPath('data.grand_total', '117.50')
                ->assertJsonPath('data.taxes.0.tax_rate_id', $rate->id)
                ->assertJsonPath('data.taxes.0.tax_amount', '17.50');
            $this->assertStringEndsWith(': VAT 15% gave way to VAT 17.5%', ActivityLog::latest('id')->value('description'));

            // The cost of the other side is asked about only once this one is recorded.
            $this->postJson("/api/v1/{$kind}/{$id}/record")->assertOk()->assertJsonPath('data.balance_due', '117.50');
            $this->postJson("/api/v1/{$kind}/{$id}/retax")->assertConflict()->assertJsonPath('message', 'Only a draft has its tax recalculated.');
        }
    }

    public function test_only_someone_who_may_edit_recalculates_it(): void
    {
        $drafts = ['sales/invoices' => $this->draft('invoices'), 'purchases' => $this->draftPurchase(), 'expenses' => $this->draftExpense()];
        $this->replaceVat();

        $this->asMember(['sales.invoices.create', 'purchases.purchases.create', 'expenses.expenses.create']);

        foreach ($drafts as $path => $id) {
            $this->postJson("/api/v1/{$path}/{$id}/retax")->assertForbidden();
        }

        // Whoever may issue or record it may edit it too - and needs no "Change Taxes on
        // Lines": the tax it takes is the one a new line would start with.
        $this->asMember(['sales.invoices.issue', 'purchases.purchases.record', 'expenses.expenses.record']);

        foreach ($drafts as $path => $id) {
            $this->withHeaders(['If-Match' => '2026-01-01T00:00:00Z'])->postJson("/api/v1/{$path}/{$id}/retax")->assertConflict();
            $this->flushHeaders()->withHeaders($this->pick($this->business));
            $this->postJson("/api/v1/{$path}/{$id}/retax")->assertOk();
        }
    }
}
