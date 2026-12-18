<?php

namespace App\Http\Resources\Loyalty;

use App\Models\User\LoyaltyPointEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One entry of a member's point ledger (Doc 21 Phase F2a, 21.23): its type
 * and what earned it, the points it moved - available and pending - and
 * the balances after it, its day and the day the points it added expire,
 * its reason, the sale it is for, and who made it: a user, or none for the
 * scheduler.
 *
 * @mixin LoyaltyPointEntry
 */
class LoyaltyPointEntryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $sale = $this->salesDocument;

        return [
            'id'              => $this->id,
            'type'            => $this->type,
            'rule'            => $this->rule,
            'points'          => $this->points,
            'pending'         => $this->pending,
            'balance'         => $this->balance,
            'pending_balance' => $this->pending_balance,
            'occurred_on'     => $this->occurred_on?->toDateString(),
            'expires_on'      => $this->expires_on?->toDateString(),
            'reason'          => $this->reason,
            'sale'            => $sale ? ['id' => $sale->id, 'type' => $sale->type->value, 'number' => $sale->number] : null,
            // Doc 21 Phase G3e: an online order's, whose invoice keeps it once the order is confirmed.
            'order'           => $this->ecommerce_order_id && $this->ecommerceOrder ? ['id' => $this->ecommerceOrder->id, 'number' => $this->ecommerceOrder->number] : null,
            'by'              => $this->user?->name,
            'source'          => $this->source,
            'created_at'      => $this->created_at?->toIso8601String(),
        ];
    }
}
