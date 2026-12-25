<?php

namespace App\Http\Requests\Api\Concerns;

use App\Services\Shared\WorkspaceAccess;
use Closure;
use Illuminate\Database\Query\Builder;

/**
 * Money moves only through an account the user may use (Doc 12 section 21):
 * the whole business's, or one that belongs to one of their locations. For a
 * Rule::exists on payment_accounts (as PaymentAccount::usableAt).
 */
trait PicksPaymentAccount
{
    protected function usableAccount(): Closure
    {
        $locations = app(WorkspaceAccess::class)->locations();
        $placed    = fn (Builder $query) => $query->select('payment_account_id')->from('payment_account_locations');

        return fn (Builder $query) => $locations === null
            ? $query
            : $query->where(fn (Builder $query) => $query
                ->whereNotIn('id', $placed)
                ->orWhereIn('id', fn (Builder $query) => $placed($query)->whereIn('location_id', $locations)));
    }
}
