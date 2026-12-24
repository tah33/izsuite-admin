<?php

namespace App\Http\Resources\Subscriptions;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A payment reported through a subscription invoice's link (Doc 20 Phase
 * G3a), as its invoice's row shows it while it waits - and as Record Payment
 * starts from it: how much, the day paid, into which account (none: another
 * way), their reference, name and note. Once recorded, the payment it became,
 * for the files kept with that.
 */
class CustomerSubscriptionPaymentReportResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                 => $this->id,
            'amount'             => $this->amount,
            'currency'           => $this->currency,
            'paid_on'            => $this->paid_on?->toDateString(),
            'payment_account_id' => $this->payment_account_id,
            'account'            => $this->account_name,
            'reference'          => $this->reference,
            'name'               => $this->name,
            'note'               => $this->note,
            'payment_id'         => $this->when((bool) $this->sales_payment_id, $this->sales_payment_id),
        ];
    }
}
