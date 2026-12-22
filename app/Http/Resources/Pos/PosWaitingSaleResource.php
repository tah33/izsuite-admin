<?php

namespace App\Http\Resources\Pos;

use App\Models\User\PosOrderPayment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A sale waiting for its payment, as its session's page lists it (Doc 18
 * section 18.10): its number, customer and total, when it was taken, what is
 * still to pay, and each payment taken for it - its method, amount,
 * reference, where it stands and why it was declined. `waiting` is false for
 * one completed before sales waited: its payment is still to confirm.
 */
class PosWaitingSaleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'       => $this->id,
            'number'   => $this->number,
            'customer' => $this->contact?->name,
            'total'    => (string) $this->grand_total,
            'currency' => $this->currency,
            'taken_at' => $this->created_at?->toIso8601String(),
            'waiting'  => $this->isWaiting(),
            'to_pay'   => $this->isWaiting() ? $this->toPay() : '0.00',
            'payments' => $this->payments->map(fn (PosOrderPayment $payment) => [
                'id'             => $payment->id,
                'method'         => $payment->method_name,
                'amount'         => (string) $payment->amount,
                'reference'      => $payment->reference,
                'status'         => $payment->status,
                'decline_reason' => $payment->decline_reason,
            ])->all(),
        ];
    }
}
