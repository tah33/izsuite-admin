<?php

namespace Tests\Feature;

use App\Models\User\Expense;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Services\User\Workspaces\SetUpNewWorkspace;
use App\Support\Permissions;
use Carbon\Carbon;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersExpensesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * A transfer's typed exchange rate and its fee, the fee of a payment, and who
 * looks after a cash account (Doc 05 sections 7.1, 13, 15 and 18).
 */
class TransferFeesTest extends TestCase
{
    use OffersExpensesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private User $user;

    private Workspace $business;

    private int $cash;

    private int $bank;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->offerExpensesLite();

        $this->travelTo(Carbon::parse('2026-10-28 10:00:00', 'UTC'));
        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        app(SetUpNewWorkspace::class)->addRoles($this->business, $this->user, 'api');
        $this->business->forceFill(['additional_currencies' => ['BDT']])->save();

        $this->cash = $this->accountOf(['name' => 'Cash', 'type' => 'cash']);
        $this->bank = $this->accountOf(['name' => 'Dollar Account', 'type' => 'bank', 'bank_name' => 'City Bank', 'opening_balance' => '1000', 'opening_balance_date' => '2026-10-01']);
    }

    private function accountOf(array $fields): int
    {
        return $this->business->paymentAccounts()->create(['currency' => 'USD', ...$fields])->id;
    }

    private function transfer(array $fields = []): TestResponse
    {
        return $this->postJson('/api/v1/account-transfers', [
            'from_account_id' => $this->bank, 'to_account_id' => $this->cash, 'transfer_date' => '2026-10-28',
            'amount' => '200', 'reference' => 'WD-1', 'complete' => true, ...$fields,
        ]);
    }

    private function balance(int $account): string
    {
        return $this->getJson("/api/v1/payment-accounts/{$account}")->assertOk()->json('data.balance');
    }

    /** Signs in someone whose role holds $permissions, in the same business. */
    private function as(array $permissions): array
    {
        $member = User::factory()->create();
        $role   = $this->business->roles()->create(['name' => 'Role '.$member->id, 'permissions' => Permissions::expand($permissions)]);
        $this->business->members()->create(['user_id' => $member->id, 'role_id' => $role->id, 'name' => $member->name, 'email' => $member->email]);
        Sanctum::actingAs($member);

        return $this->pick($this->business);
    }

    public function test_a_fee_is_recorded_as_a_paid_expense_and_goes_with_the_transfer_when_that_is_voided(): void
    {
        $transfer = $this->transfer(['fee' => '2.50'])->assertCreated()->assertJsonPath('data.fee', '2.50')->assertJsonPath('data.fees.0.amount', '2.50')->json('data');

        $expense = Expense::sole();
        $this->assertSame(['797.50', '200.00'], [$this->balance($this->bank), $this->balance($this->cash)]);
        $this->getJson("/api/v1/expenses/{$expense->id}")->assertOk()
            ->assertJsonPath('data.status', 'recorded')
            ->assertJsonPath('data.payment_status', 'paid')
            ->assertJsonPath('data.payee.name', 'City Bank')
            ->assertJsonPath('data.lines.0.category', 'Bank Charges')
            ->assertJsonPath('data.lines.0.description', 'Fee on transfer WD-1')
            ->assertJsonPath('data.fee_for', ['type' => 'transfer', 'id' => $transfer['id'], 'label' => 'transfer WD-1', 'account_id' => $this->bank]);

        // The same fee on the same day again is no duplicate.
        $this->transfer(['fee' => '2.50', 'reference' => 'WD-2'])->assertCreated();
        $this->assertSame('595.00', $this->balance($this->bank));

        $this->postJson("/api/v1/account-transfers/{$transfer['id']}/void", ['reason' => 'Wrong amount'])->assertOk()->assertJsonPath('data.fees', []);
        $this->assertSame(['797.50', '200.00'], [$this->balance($this->bank), $this->balance($this->cash)]);
        $this->assertSame(['void', 'Transfer WD-1 was voided.'], [$expense->refresh()->status->value, $expense->status_reason]);
    }

    public function test_a_draft_s_fee_is_recorded_once_it_is_completed_and_one_already_voided_is_left_alone(): void
    {
        $id = $this->transfer(['fee' => '3', 'complete' => false])->assertCreated()->assertJsonPath('data.fee', '3.00')->assertJsonPath('data.fees', [])->json('data.id');
        $this->assertSame(0, Expense::count());

        $this->postJson("/api/v1/account-transfers/{$id}/complete")->assertOk()->assertJsonCount(1, 'data.fees');
        $expense = Expense::sole();
        $this->postJson("/api/v1/expenses/payments/{$expense->payments()->sole()->id}/reverse", ['reason' => 'Not charged'])->assertOk();
        $this->postJson("/api/v1/expenses/{$expense->id}/void", ['reason' => 'Not charged'])->assertOk();
        $this->assertSame('800.00', $this->balance($this->bank));

        $this->postJson("/api/v1/account-transfers/{$id}/void")->assertOk();
        $this->assertSame(['1000.00', 'Not charged'], [$this->balance($this->bank), $expense->refresh()->status_reason]);

        // None entered, or none at all: no expense.
        $this->transfer(['fee' => '0'])->assertCreated()->assertJsonPath('data.fee', null);
        $this->assertSame(1, Expense::count());
    }

    public function test_a_fee_takes_a_role_that_may_record_and_pay_expenses(): void
    {
        $cashier = $this->as(['payment_accounts.view', 'payment_accounts.transfer']);

        $this->withHeaders($cashier);
        $this->transfer(['fee' => '2.50'])->assertJsonValidationErrors(['fee' => 'A fee is recorded as an expense']);
        $this->transfer()->assertCreated()->assertJsonPath('data.fees', []);
    }

    public function test_the_exchange_rate_can_be_entered_and_what_arrives_follows_it(): void
    {
        $taka = $this->accountOf(['name' => 'Taka Account', 'type' => 'bank', 'currency' => 'BDT']);

        $this->transfer(['to_account_id' => $taka, 'exchange_rate' => '121.37'])->assertCreated()
            ->assertJsonPath('data.amount_received', '24274.00')
            ->assertJsonPath('data.exchange_rate', '121.37000000');

        // Both, and they agree to the cent: the rate stays as it was typed. When they do not, what arrived counts.
        $this->transfer(['to_account_id' => $taka, 'amount' => '33.33', 'exchange_rate' => '121.37', 'amount_received' => '4045.26'])->assertJsonPath('data.exchange_rate', '121.37000000');
        $this->transfer(['to_account_id' => $taka, 'amount' => '100', 'exchange_rate' => '121.37', 'amount_received' => '12000'])->assertJsonPath('data.exchange_rate', '120.00000000');

        $this->transfer(['to_account_id' => $taka])->assertJsonValidationErrors(['amount_received' => 'Enter what arrived in Taka Account, in BDT, or the exchange rate.']);
        $this->transfer(['to_account_id' => $taka, 'amount' => '1', 'exchange_rate' => '0.001'])->assertJsonValidationErrors(['exchange_rate' => 'At that rate nothing would arrive.']);
        // Between accounts in one currency there is no rate to enter.
        $this->transfer(['exchange_rate' => '5'])->assertCreated()->assertJsonPath('data.exchange_rate', '1.00000000')->assertJsonPath('data.amount_received', '200.00');
    }

    public function test_an_expense_can_be_the_fee_of_a_payment_and_both_say_so(): void
    {
        $category = $this->business->expenseCategories()->create(['name' => 'Bank Charges']);
        $rent     = $this->business->expenseCategories()->create(['name' => 'Rent']);
        $line     = fn (int $id, string $amount) => ['expense_category_id' => $id, 'quantity' => '1', 'unit_price' => $amount];
        $save     = fn (array $fields) => $this->postJson('/api/v1/expenses', ['payee_name' => 'Landlord', 'document_date' => '2026-10-28', 'currency' => 'USD', 'lines' => [$line($rent->id, '500')], ...$fields]);

        $bill = $save([])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/expenses/{$bill}/record")->assertOk();
        $payment = $this->postJson("/api/v1/expenses/{$bill}/payments", ['payment_date' => '2026-10-28', 'payment_account_id' => $this->bank, 'amount' => '500'])->assertCreated()->json('data');

        $this->getJson("/api/v1/expenses/defaults?fee_for_type=expense_payment&fee_for_id={$payment['id']}")->assertOk()
            ->assertJsonPath('data.currency', 'USD')
            ->assertJsonPath('data.fee.label', "payment {$payment['number']}")
            ->assertJsonPath('data.fee.account_id', $this->bank)
            ->assertJsonPath('data.fee.payee_name', 'City Bank')
            ->assertJsonPath('data.fee.category_id', $category->id)
            ->assertJsonPath('data.fee.description', "Fee on payment {$payment['number']}");

        $fee = $save(['payee_name' => 'City Bank', 'fee_for_type' => 'expense_payment', 'fee_for_id' => $payment['id'], 'lines' => [$line($category->id, '1.25')]])
            ->assertCreated()->assertJsonPath('data.fee_for.id', $payment['id'])->json('data.id');
        $this->getJson("/api/v1/expenses/payments/{$payment['id']}")->assertOk()->assertJsonPath('data.fees.0.id', $fee)->assertJsonPath('data.fees.0.amount', '1.25');

        // Left out as it is edited, the link stays.
        $this->putJson("/api/v1/expenses/{$fee}", ['payee_name' => 'City Bank', 'document_date' => '2026-10-28', 'currency' => 'USD', 'lines' => [$line($category->id, '1.50')]])->assertOk()->assertJsonPath('data.fee_for.id', $payment['id']);

        $save(['fee_for_type' => 'expense_payment', 'fee_for_id' => 999999])->assertJsonValidationErrors(['fee_for_id' => 'Choose one of this business\'s transfers or payments.']);
        $save(['fee_for_type' => 'invoice', 'fee_for_id' => 1])->assertJsonValidationErrors('fee_for_type');
        $this->getJson('/api/v1/expenses/defaults')->assertOk()->assertJsonPath('data.fee', null);
    }

    public function test_a_cash_account_has_a_responsible_user_and_archiving_takes_its_own_permission(): void
    {
        $this->assertSame([['id' => $this->user->id, 'name' => $this->user->name]], $this->getJson('/api/v1/payment-accounts/people')->assertOk()->json('data'));

        $fields = ['type' => 'cash', 'name' => 'Cash', 'currency' => 'USD', 'responsible_user_id' => $this->user->id];
        $this->putJson("/api/v1/payment-accounts/{$this->cash}", $fields)->assertOk()->assertJsonPath('data.responsible.name', $this->user->name);
        $this->putJson("/api/v1/payment-accounts/{$this->cash}", [...$fields, 'responsible_user_id' => User::factory()->create()->id])->assertJsonValidationErrors(['responsible_user_id' => 'Choose a member of this business.']);

        $this->withHeaders($this->as(['payment_accounts.view', 'payment_accounts.edit']));
        $this->putJson("/api/v1/payment-accounts/{$this->cash}", [...$fields, 'is_active' => true])->assertOk();
        $this->putJson("/api/v1/payment-accounts/{$this->cash}", [...$fields, 'is_active' => false])->assertJsonValidationErrors(['is_active' => 'Your role does not allow archiving or restoring a payment account.']);
        $this->postJson("/api/v1/payment-accounts/{$this->cash}/deactivate")->assertForbidden();

        $this->withHeaders($this->as(['payment_accounts.view', 'payment_accounts.activate']));
        $this->postJson("/api/v1/payment-accounts/{$this->cash}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);
        $this->postJson("/api/v1/payment-accounts/{$this->cash}/activate")->assertOk();
        $this->getJson('/api/v1/payment-accounts/people')->assertForbidden();
    }
}
