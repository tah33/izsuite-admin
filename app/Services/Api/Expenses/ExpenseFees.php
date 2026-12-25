<?php

namespace App\Services\Api\Expenses;

use App\Models\User\AccountTransfer;
use App\Models\User\Expense;
use App\Models\User\ExpenseCategory;
use App\Models\User\ExpensePayment;
use App\Models\User\SalesPayment;
use App\Models\User\SupplierPayment;
use App\Models\User\Workspace;
use App\Repositories\User\AccountTransferRepository;
use App\Repositories\User\ExpenseCategoryRepository;
use App\Repositories\User\ExpensePaymentRepository;
use App\Repositories\User\SalesPaymentRepository;
use App\Repositories\User\SupplierPaymentRepository;
use App\Services\Shared\WorkspaceAccess;

/**
 * The fee of a transfer or a payment (Doc 05 section 15): an expense of its
 * own, linked to what it was charged on, and never taken off an account
 * without one. This finds what a fee is for and says what its expense starts
 * with.
 */
class ExpenseFees
{
    public function __construct(
        protected AccountTransferRepository $accountTransferRepository,
        protected SalesPaymentRepository $salesPaymentRepository,
        protected SupplierPaymentRepository $supplierPaymentRepository,
        protected ExpensePaymentRepository $expensePaymentRepository,
        protected ExpenseCategoryRepository $expenseCategoryRepository,
        protected WorkspaceAccess $access,
    ) {}

    /** The business's transfer or payment with that id, at a location the user may use - or none. */
    public function source(Workspace $workspace, ?string $type, int $id): AccountTransfer|SalesPayment|SupplierPayment|ExpensePayment|null
    {
        $source = match ($type) {
            'transfer'         => $this->accountTransferRepository->findFor($workspace, $id),
            'payment'          => $this->salesPaymentRepository->findFor($workspace, $id),
            'supplier_payment' => $this->supplierPaymentRepository->findFor($workspace, $id),
            'expense_payment'  => $this->expensePaymentRepository->findFor($workspace, $id),
            default            => null,
        };

        $location = $source ? $this->location($source) : null;

        return $location !== null && ! $this->access->usesLocation($location) ? null : $source;
    }

    /**
     * What $expense is the fee of, for its page and form: its kind and id,
     * what it is called, and the account it was taken from.
     */
    public function shown(Expense $expense): ?array
    {
        $source = $expense->fee_for_id ? $this->source($expense->workspace, $expense->fee_for_type, $expense->fee_for_id) : null;

        return $source ? $this->link($expense->fee_for_type, $source) : null;
    }

    public function link(string $type, AccountTransfer|SalesPayment|SupplierPayment|ExpensePayment $source): array
    {
        return [
            'type'       => $type,
            'id'         => $source->id,
            'label'      => $this->label($source),
            'account_id' => $source instanceof AccountTransfer ? $source->from_account_id : $source->payment_account_id,
        ];
    }

    /** What it is called where its fee names it: "transfer DEP-1" or "payment RCT-00001". */
    public function label(AccountTransfer|SalesPayment|SupplierPayment|ExpensePayment $source): string
    {
        return $source instanceof AccountTransfer ? "transfer {$source->reference}" : "payment {$source->number}";
    }

    /**
     * What the expense for a fee on $source starts with: the account it was
     * taken from as its payee, that account's currency, the same day and
     * location, and a line under Bank Charges, if the business has it.
     */
    public function defaults(Workspace $workspace, AccountTransfer|SalesPayment|SupplierPayment|ExpensePayment $source): array
    {
        $account = $source instanceof AccountTransfer ? $source->fromAccount : $source->account;

        return [
            'document_date' => $source instanceof AccountTransfer ? $source->transfer_date : $source->payment_date,
            'currency'      => $account->currency,
            'location_id'   => $this->location($source),
            'payee_name'    => $account->bank_name ?: $account->name,
            'reference'     => $source instanceof AccountTransfer ? $source->reference : $source->number,
            'category_id'   => $this->category($workspace)?->id,
            'description'   => "Fee on {$this->label($source)}",
        ];
    }

    /** The category a fee goes under - one of the starter list - while the business has it. */
    public function category(Workspace $workspace): ?ExpenseCategory
    {
        return $this->expenseCategoryRepository->activeFor($workspace)->first(fn (ExpenseCategory $category) => strcasecmp($category->name, ExpenseCategory::FEES) === 0);
    }

    /** Where it is: an old transfer has no location of its own, so it is where the money left. */
    private function location(AccountTransfer|SalesPayment|SupplierPayment|ExpensePayment $source): ?int
    {
        return $source->location_id ?? ($source instanceof AccountTransfer ? $source->fromAccount?->onlyLocation() : null);
    }
}
