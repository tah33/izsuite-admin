<?php

namespace App\Http\Resources\Pos;

use App\Models\User\PosOrder;
use App\Models\User\PosOrderPayment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A POS sale as the Orders page lists it (Doc 18 Phase G1): its receipt
 * number, where it stands (section 18.10) and when it was taken, its
 * register, session and cashier, its customer, its total and how it was
 * paid, what returns have credited of it, and - once completed - its invoice,
 * the formal one's number once it has one. One cancelled says why.
 */
class PosOrderListResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'           => $this->id,
            'number'       => $this->number,
            'status'       => $this->status,
            'sold_at'      => ($this->completed_at ?? $this->created_at)?->toIso8601String(),
            'cancel_reason' => $this->cancel_reason,
            'register'     => $this->register ? "{$this->register->name} ({$this->register->code})" : null,
            'session'      => $this->session ? ['id' => $this->session->id, 'number' => $this->session->number] : null,
            'cashier'      => $this->cashier?->name,
            'customer'     => $this->contact?->name,
            'total'        => (string) $this->grand_total,
            'currency'     => $this->currency,
            // Doc 21 Phase H2c: gift cards first, which paid before the register's methods.
            'paid_by'      => $this->status === PosOrder::CANCELLED ? [] : [
                ...(bccomp((string) $this->gift_card_amount, '0', 2) > 0 ? ['Gift card'] : []),
                ...$this->payments->where('status', '!=', PosOrderPayment::DECLINED)->map(fn (PosOrderPayment $payment) => $payment->method_name.($payment->isPending() ? ' (pending)' : ''))->unique()->values()->all(),
            ],
            'returned'     => \App\Support\Decimal::round((string) ($this->returns_sum_total ?? '0')),
            'invoice'      => $this->invoice && $this->status === PosOrder::COMPLETED ? ['id' => $this->invoice->id, 'number' => $this->invoice->number] : null,
        ];
    }
}
