<?php

namespace App\Http\Requests\Api\Expenses;

use App\Http\Requests\Api\Sales\SalesDefaultsRequest;
use App\Models\User\Expense;
use Illuminate\Validation\Rule;

/** What a new expense's defaults follow: a sale's, and the transfer or payment it is the fee of (Doc 05 section 15). */
class ExpenseDefaultsRequest extends SalesDefaultsRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'fee_for_type' => ['nullable', 'required_with:fee_for_id', Rule::in(array_keys(Expense::FEE_FOR))],
            'fee_for_id'   => ['nullable', 'required_with:fee_for_type', 'integer'],
        ];
    }
}
