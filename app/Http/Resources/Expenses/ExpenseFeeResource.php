<?php

namespace App\Http\Resources\Expenses;

use App\Enums\ExpenseStatus;
use App\Http\Resources\Concerns\HidesValues;
use App\Models\User\Expense;
use App\Services\Shared\WorkspaceAccess;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The fee of a transfer or a payment, as that shows it: the expense it was
 * recorded as (Doc 05 section 15).
 */
class ExpenseFeeResource extends JsonResource
{
    use HidesValues;

    /** $source's fees, with feeExpenses loaded - for a user who may view expenses, and without void ones. */
    public static function of(Model $source): AnonymousResourceCollection
    {
        $fees = app(WorkspaceAccess::class)->can('expenses.expenses.view') ? $source->feeExpenses : collect();

        return self::collection($fees->reject(fn (Expense $expense) => $expense->status === ExpenseStatus::Void)->values());
    }

    public function toArray(Request $request): array
    {
        return $this->hideValues('expenses', [
            'id'       => $this->id,
            'number'   => $this->number,
            'currency' => $this->currency,
            'amount'   => $this->grand_total,
        ], ['amount']);
    }
}
