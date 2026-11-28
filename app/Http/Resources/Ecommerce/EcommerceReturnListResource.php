<?php

namespace App\Http\Resources\Ecommerce;

use App\Models\User\EcommerceReturn;
use App\Models\User\EcommerceReturnLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A return request as the Returns page lists it (Doc 19 Phase I1a): its
 * number, when it came and where it stands, its storefront, its order, the
 * customer, its products, why and what they would like. The whole request
 * comes from its own address.
 *
 * @property EcommerceReturn $resource
 */
class EcommerceReturnListResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $return = $this->resource;
        $order  = $return->order;

        return [
            'id'           => $return->id,
            'number'       => $return->number,
            'requested_at' => $return->created_at?->toIso8601String(),
            'status'       => $return->status,
            'storefront'   => $return->storefront?->name,
            'order'        => ['id' => $order->id, 'number' => $order->number],
            'customer'     => ['name' => $order->customer['name'] ?? null, 'email' => $order->customer_email],
            'lines'        => $return->lines->map(fn (EcommerceReturnLine $line) => ['title' => $line->title, 'quantity' => (int) $line->quantity])->all(),
            'reason'       => $return->reason,
            'resolution'   => $return->resolution,
        ];
    }
}
