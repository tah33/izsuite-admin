<?php

namespace App\Http\Resources\Ecommerce;

use App\Models\User\EcommerceReturn;
use App\Models\User\EcommerceReturnLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A return request as its customer is shown it on their order's page (Doc
 * 19 Phase I1a): its number, where it stands and when it was asked for, what
 * goes back, why and what they would like - and the business's instructions
 * once approved, or its reason once rejected. From Phase I1b: the day it was
 * received, each product that did not come back marked missing - never its
 * condition or the business's note - or the business's reason for cancelling
 * it, or that they withdrew it themselves. From Phase I3, how it was
 * completed - refunded, or a replacement or its repaired products sent, the
 * day they went with the carrier and tracking - never who sent them.
 *
 * @property EcommerceReturn $resource
 */
class StoreReturnResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $return   = $this->resource;
        $received = $return->status === EcommerceReturn::RECEIVED;
        // Phase I3: a product not returned stays marked once the return is completed - it is not sent again.
        $came     = $received || $return->status === EcommerceReturn::COMPLETED;

        return [
            'number'       => $return->number,
            'status'       => $return->status,
            'requested_at' => $return->created_at?->toIso8601String(),
            'lines'        => $return->lines->map(fn (EcommerceReturnLine $line) => [
                'title'    => $line->title,
                'quantity' => (int) $line->quantity,
                'missing'  => $came && $line->condition === EcommerceReturn::NOT_RETURNED,
            ])->all(),
            'reason'       => $return->reason,
            'resolution'   => $return->resolution,
            'comments'     => $return->comments,
            'instructions' => $return->status === EcommerceReturn::APPROVED ? $return->instructions : null,
            'rejection'    => $return->status === EcommerceReturn::REJECTED ? $return->rejection_reason : null,
            // Phase I1b.
            'received_on'  => $received ? $return->received_on?->toDateString() : null,
            'cancellation' => $return->status === EcommerceReturn::CANCELLED ? $return->cancel_reason : null,
            'withdrawn'    => $return->withdrawn(),
            // Phase I3: how it was completed - refund, replacement or repair - and, sent, the day, carrier and tracking.
            'completed_as' => $return->status === EcommerceReturn::COMPLETED ? $return->completed_as : null,
            'sent'         => $return->sent_on ? [
                'on'              => $return->sent_on->toDateString(),
                'carrier'         => $return->carrier,
                'tracking_number' => $return->tracking_number,
                'tracking_url'    => $return->tracking_url,
            ] : null,
        ];
    }
}
