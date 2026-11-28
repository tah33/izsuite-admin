<?php

namespace App\Http\Resources\Ecommerce;

use App\Models\User\EcommerceReturn;
use App\Models\User\EcommerceReturnLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A return request whole, as its View shows it (Doc 19 Phase I1a): its
 * number, where it stands and when it was asked for, its storefront and
 * order, the customer (from their account, or as a guest), its products, why,
 * what they would like and their comments - and the business's answer: its
 * instructions or its reason, when, and by whom.
 *
 * @property EcommerceReturn $resource
 */
class EcommerceReturnResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $return = $this->resource;
        $order  = $return->order;

        return [
            'id'               => $return->id,
            'number'           => $return->number,
            'status'           => $return->status,
            'requested_at'     => $return->created_at?->toIso8601String(),
            'storefront'       => $return->storefront?->name,
            'order'            => ['id' => $order->id, 'number' => $order->number],
            'customer'         => ['name' => $order->customer['name'] ?? null, 'email' => $order->customer_email, 'account' => $return->storefront_customer_id !== null],
            'lines'            => $return->lines->map(fn (EcommerceReturnLine $line) => ['title' => $line->title, 'quantity' => (int) $line->quantity])->all(),
            'reason'           => $return->reason,
            'resolution'       => $return->resolution,
            'comments'         => $return->comments,
            'instructions'     => $return->instructions,
            'rejection_reason' => $return->rejection_reason,
            'decided_at'       => $return->decided_at?->toIso8601String(),
            'decided_by'       => $return->decider ? trim("{$return->decider->first_name} {$return->decider->last_name}") : null,
        ];
    }
}
