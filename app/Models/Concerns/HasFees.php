<?php

namespace App\Models\Concerns;

use App\Models\User\Expense;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A transfer or payment that may have cost a fee, which is an expense of its
 * own (Doc 05 section 15). Expense::FEE_FOR names each kind that can.
 */
trait HasFees
{
    public function feeExpenses(): HasMany
    {
        return $this->hasMany(Expense::class, 'fee_for_id')->where('fee_for_type', array_search(self::class, Expense::FEE_FOR, true));
    }
}
