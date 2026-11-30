<?php

namespace App\Http\Resources\Ecommerce;

use App\Models\User\EcommerceReturn;
use App\Models\User\EcommerceReturnLine;
use App\Models\User\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A return request whole, as its View shows it (Doc 19 Phase I1a): its
 * number, where it stands and when it was asked for, its storefront and
 * order, the customer (from their account, or as a guest), its products, why,
 * what they would like and their comments - and the business's answer: its
 * instructions or its reason, when, and by whom. From Phase I1b each product
 * by its return line with its condition, the day it was received, the note
 * and who recorded it - or why, when and by whom it was cancelled, none of
 * the business when its customer withdrew it. From Phase I2a, its refund;
 * from Phase I3, how it was completed - by its refund, a replacement or a
 * repair - and, for the last two, the day they went, carrier, tracking and
 * by whom.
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
            // Phase I2a: with its currency, for its refund's amounts.
            'order'            => ['id' => $order->id, 'number' => $order->number, 'currency' => $order->currency],
            'customer'         => ['name' => $order->customer['name'] ?? null, 'email' => $order->customer_email, 'account' => $return->storefront_customer_id !== null],
            'lines'            => $return->lines->map(fn (EcommerceReturnLine $line) => ['id' => $line->id, 'title' => $line->title, 'quantity' => (int) $line->quantity, 'condition' => $line->condition])->all(),
            'reason'           => $return->reason,
            'resolution'       => $return->resolution,
            'comments'         => $return->comments,
            'instructions'     => $return->instructions,
            'rejection_reason' => $return->rejection_reason,
            'decided_at'       => $return->decided_at?->toIso8601String(),
            'decided_by'       => self::nameOf($return->decider),
            // Phase I1b.
            'received_on'      => $return->received_on?->toDateString(),
            'received_note'    => $return->received_note,
            'received_by'      => self::nameOf($return->receiver),
            'cancel_reason'    => $return->cancel_reason,
            'cancelled_at'     => $return->cancelled_at?->toIso8601String(),
            'cancelled_by'     => self::nameOf($return->canceller),
            'withdrawn'        => $return->withdrawn(),
            // Phase I2a: its refund, once it is completed so.
            'refund'           => $return->refund ? new EcommerceRefundResource($return->refund) : null,
            // Phase I3: how it was completed - refund, replacement or repair - and, sent, the day, carrier, tracking and by whom.
            'completed_as'     => $return->completed_as,
            'sent'             => $return->sent_on ? [
                'on'              => $return->sent_on->toDateString(),
                'carrier'         => $return->carrier,
                'tracking_number' => $return->tracking_number,
                'tracking_url'    => $return->tracking_url,
                'by'              => self::nameOf($return->sender),
            ] : null,
        ];
    }

    private static function nameOf(?User $user): ?string
    {
        return $user ? trim("{$user->first_name} {$user->last_name}") : null;
    }
}
