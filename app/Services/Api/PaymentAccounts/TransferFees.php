<?php

namespace App\Services\Api\PaymentAccounts;

use App\Enums\ExpenseStatus;
use App\Models\User\AccountTransfer;
use App\Models\User\ExpenseCategory;
use App\Models\User\ExpensePayment;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\AccountTransferRepository;
use App\Repositories\User\ExpenseCategoryRepository;
use App\Services\Api\BusinessSetup\ExchangeRateService;
use App\Services\Api\Expenses\ExpenseFees;
use App\Services\Api\Expenses\ExpenseFlow;
use App\Services\Api\Expenses\ExpensePaymentService;
use App\Services\Api\Expenses\ExpenseService;
use App\Services\Shared\LocationAccess;
use App\Services\Shared\WorkspaceAccess;
use App\Services\User\Apps\WorkspaceApps;
use Illuminate\Validation\ValidationException;

/**
 * What a transfer cost (Doc 05 sections 13 and 15). A fee entered on a
 * transfer is recorded with it as an expense under Bank Charges, paid from
 * the From account: the account's balance and the expense reports both have
 * it, and nothing is taken off without a transaction of its own. Voiding the
 * transfer takes that expense back too, so a transfer entered again does not
 * count its fee twice.
 *
 * It needs an Expenses app, and a role that may record and pay expenses.
 */
class TransferFees
{
    private const PERMISSIONS = ['expenses.expenses.create', 'expenses.expenses.record', 'expenses.payments.record'];

    public function __construct(
        protected ExpenseService $expenseService,
        protected ExpenseFlow $expenseFlow,
        protected ExpensePaymentService $expensePaymentService,
        protected ExpenseFees $expenseFees,
        protected ExpenseCategoryRepository $expenseCategoryRepository,
        protected AccountTransferRepository $accountTransferRepository,
        protected ExchangeRateService $exchangeRateService,
        protected LocationAccess $locationAccess,
        protected WorkspaceAccess $access,
    ) {}

    /** Whether the signed-in user may enter a fee on a transfer. */
    public function allowed(Workspace $workspace): bool
    {
        return WorkspaceApps::for($workspace)->has('expenses')
            && array_filter(self::PERMISSIONS, fn (string $permission) => ! $this->access->can($permission)) === [];
    }

    /** A fee is refused as it is entered, not once the transfer is completed. */
    public function check(Workspace $workspace, ?string $fee): void
    {
        if ($fee !== null && bccomp($fee, '0', 2) > 0 && ! $this->allowed($workspace)) {
            throw ValidationException::withMessages(['fee' => 'A fee is recorded as an expense: that takes the Expenses app, and a role that may record and pay expenses.']);
        }
    }

    /** The fee of a transfer being completed, as a recorded and paid expense. Runs in the transfer's transaction. */
    public function record(Workspace $workspace, AccountTransfer $transfer, User $user): void
    {
        if ($transfer->fee === null || bccomp((string) $transfer->fee, '0', 2) <= 0) {
            return;
        }

        $this->accountTransferRepository->loadShown($transfer);

        $start    = $this->expenseFees->defaults($workspace, $transfer);
        $category = $this->expenseFees->category($workspace) ?? $this->expenseCategoryRepository->create($workspace, ['name' => ExpenseCategory::FEES]);

        $expense = $this->expenseService->create($workspace, $user, [
            'payee_name'    => $start['payee_name'],
            'location_id'   => $start['location_id'] ?? $this->locationAccess->defaultFor($workspace),
            'document_date' => $transfer->transfer_date,
            'payment_terms' => 0,
            'currency'      => $start['currency'],
            // The business's rate of that day, or the one the transfer itself was valued at.
            'exchange_rate' => $this->exchangeRateService->rateOn($workspace, $start['currency'], $transfer->transfer_date)
                ?? bcdiv((string) $transfer->base_amount, (string) $transfer->amount, 8),
            'reference'     => $start['reference'],
            'fee_for_type'  => 'transfer',
            'fee_for_id'    => $transfer->id,
            'lines'         => [[
                'expense_category_id' => $category->id,
                'description'         => $start['description'],
                'quantity'            => '1',
                'unit_price'          => (string) $transfer->fee,
                'tax_rate_id'         => null,
            ]],
        ]);

        // Two transfers a day may well cost the same: that is no duplicate.
        $this->expenseFlow->record($workspace, $expense->id, $user, ['confirmed' => true]);
        $this->expensePaymentService->record($workspace, $expense->id, $user, [
            'payment_date'       => $transfer->transfer_date,
            'payment_account_id' => $transfer->from_account_id,
            'amount'             => (string) $transfer->fee,
            'reference'          => $transfer->reference,
        ]);

        $this->accountTransferRepository->update($transfer, ['fee_expense_id' => $expense->id]);
    }

    /** A voided transfer's fee, taken back with it: its payment reversed and its expense voided, unless someone did so already. */
    public function void(Workspace $workspace, AccountTransfer $transfer, User $user): void
    {
        if ($transfer->fee_expense_id === null) {
            return;
        }

        $expense = $this->expenseService->find($workspace, $transfer->fee_expense_id);

        if ($expense->status !== ExpenseStatus::Recorded) {
            return;
        }

        $reason = "Transfer {$transfer->reference} was voided.";

        $expense->payments->filter(fn (ExpensePayment $payment) => $payment->isCompleted())
            ->each(fn (ExpensePayment $payment) => $this->expensePaymentService->reverse($workspace, $payment->id, $user, $reason));

        $this->expenseFlow->void($workspace, $expense->id, $user, $reason);
    }
}
