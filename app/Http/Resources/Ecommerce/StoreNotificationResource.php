<?php

namespace App\Http\Resources\Ecommerce;

use App\Models\User\EcommerceOrderEmail;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One of a storefront customer's notifications, on their account (Doc 19
 * Phase I5): an e-mail sent about one of their orders - its kind, its order
 * (to open on their account) and when it was sent.
 *
 * @property EcommerceOrderEmail $resource
 */
class StoreNotificationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $email = $this->resource;

        return [
            'kind'  => $email->kind,
            'order' => ['id' => $email->order->id, 'number' => $email->order->number],
            'at'    => $email->sent_at?->toIso8601String(),
        ];
    }
}
