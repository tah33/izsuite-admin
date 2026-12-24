<?php

namespace Tests\Feature;

use App\Models\User\Contact;
use App\Models\User\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\OffersExpensesLite;
use Tests\Concerns\OffersPurchasesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * "The same cost is not recorded as both a Purchase and an Expense" (Doc 09
 * section 3, Doc 10 section 2): one from the same supplier with the same
 * number, or - unless both have a number - of the same day and amount, is
 * asked about before it is recorded on the other side too.
 */
class SameCostTwiceTest extends TestCase
{
    use OffersExpensesLite;
    use OffersPurchasesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private User $user;

    private Contact $supplier;

    private int $rent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->offerPurchasesLite();
        $this->offerExpensesLite();

        $this->user = $this->signIn();
        $this->travelTo(Carbon::parse('2026-10-28 10:00:00', 'UTC'));

        $business       = $this->businessOf($this->user);
        $this->supplier = $business->contacts()->create(['contact_type' => 'business', 'role' => 'supplier', 'name' => 'Karim Stores']);
        $this->rent     = $business->expenseCategories()->create(['name' => 'Rent'])->id;
    }

    /** A draft purchase of $amount with the supplier's $number - its id. */
    private function purchase(?string $number, string $amount = '80.00', array $fields = []): int
    {
        return $this->postJson('/api/v1/purchases', [
            'contact_id' => $this->supplier->id, 'document_date' => '2026-10-28', 'currency' => 'USD', 'supplier_invoice_number' => $number,
            'lines'      => [['name' => 'Paper', 'quantity' => '1', 'unit_price' => $amount]], ...$fields,
        ])->assertCreated()->json('data.id');
    }

    /** A draft expense of $amount with receipt $number - its id. */
    private function expense(?string $number, string $amount = '80.00', array $fields = []): int
    {
        return $this->postJson('/api/v1/expenses', [
            'contact_id' => $this->supplier->id, 'document_date' => '2026-10-28', 'currency' => 'USD', 'receipt_number' => $number,
            'lines'      => [['expense_category_id' => $this->rent, 'quantity' => '1', 'unit_price' => $amount]], ...$fields,
        ])->assertCreated()->json('data.id');
    }

    private function record(string $kind, int $id, array $fields = []): TestResponse
    {
        return $this->postJson("/api/v1/{$kind}/{$id}/record", $fields);
    }

    public function test_an_expense_that_may_be_a_purchase_already_is_asked_about(): void
    {
        $this->record('purchases', $this->purchase('KS-7'))->assertOk();

        // The same number, whatever the day and amount.
        $same = $this->expense('KS-7', '12.00', ['document_date' => '2026-10-20']);
        $this->record('expenses', $same)
            ->assertUnprocessable()
            ->assertJsonPath('errors.duplicate.0', 'PUR-00001 is a purchase from the same supplier with this number, KS-7. Record this as an expense too?');
        $this->record('expenses', $same, ['confirmed' => true])->assertOk();

        // Another number is another receipt, whatever the amount.
        $this->record('expenses', $this->expense('R-99'))->assertOk();

        // No number: the same day and amount, a supplier's name typed in however it is written.
        $typed = $this->expense(null, '80.00', ['contact_id' => null, 'payee_name' => 'KARIM stores']);
        $this->record('expenses', $typed)
            ->assertUnprocessable()
            ->assertJsonPath('errors.duplicate.0', 'PUR-00001 is a purchase from the same supplier, of the same day and amount. Record this as an expense too?');

        $this->record('expenses', $this->expense(null, '81.00', ['contact_id' => null, 'payee_name' => 'Karim Stores']))->assertOk();
        $this->record('expenses', $this->expense(null, '80.00', ['contact_id' => null, 'payee_name' => 'Rahman & Sons']))->assertOk();
    }

    public function test_a_purchase_that_may_be_an_expense_already_is_asked_about(): void
    {
        $this->record('expenses', $this->expense('R-1'))->assertOk();
        $this->record('expenses', $this->expense(null, '45.00', ['contact_id' => null, 'payee_name' => 'karim stores']))->assertOk();

        $this->record('purchases', $this->purchase('R-1', '10.00'))
            ->assertUnprocessable()
            ->assertJsonPath('errors.duplicate.0', 'EXP-00001 is an expense to the same supplier with this number, R-1. Record this as a purchase too?');

        // The supplier's own invoice date counts as well as the purchase's.
        $late = $this->purchase('KS-9', '45.00', ['document_date' => '2026-10-29', 'supplier_invoice_date' => '2026-10-28']);
        $this->record('purchases', $late)
            ->assertUnprocessable()
            ->assertJsonPath('errors.duplicate.0', 'EXP-00002 is an expense to the same supplier, of the same day and amount. Record this as a purchase too?');
        $this->record('purchases', $late, ['confirmed' => true])->assertOk();
    }

    public function test_drafts_voided_ones_and_other_businesses_are_never_asked_about(): void
    {
        $this->purchase('KS-7');
        $this->record('expenses', $this->expense('KS-7'))->assertOk();

        $voided = $this->purchase('KS-8', '30.00');
        $this->record('purchases', $voided)->assertOk();
        $this->postJson("/api/v1/purchases/{$voided}/void", ['reason' => 'Entered by mistake'])->assertOk();
        $this->record('expenses', $this->expense('KS-8', '30.00'))->assertOk();

        // Another business's purchase with the same number and supplier name is its own.
        $other = User::factory()->create();
        $this->signIn($other);
        $theirs = $this->businessOf($other)->contacts()->create(['contact_type' => 'business', 'role' => 'supplier', 'name' => 'Karim Stores']);
        $this->record('purchases', $this->purchase('KS-77', '60.00', ['contact_id' => $theirs->id]))->assertOk();

        $this->signIn($this->user);
        $this->record('expenses', $this->expense('KS-77', '60.00'))->assertOk();
    }

    public function test_switched_off_in_settings_nothing_is_asked(): void
    {
        $this->record('purchases', $this->purchase('KS-7'))->assertOk();
        $this->putJson('/api/v1/business-settings/expenses', ['payment_terms' => 30, 'notes' => null, 'duplicate_check' => false])->assertOk();

        $this->record('expenses', $this->expense('KS-7'))->assertOk();
    }
}
