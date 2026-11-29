<?php

namespace App\Services\Api\Ecommerce;

use App\Mail\StoreReturnMail;
use App\Models\User\EcommerceOrderEmail;
use App\Models\User\EcommerceReturn;
use App\Models\User\EcommerceReturnLine;
use App\Repositories\User\EcommerceReturnRepository;
use App\Services\Documents\DocumentFormat;
use Illuminate\Support\Facades\Mail;

/**
 * A return update to an online order's customer (Doc 19 sections 19.33 and
 * 19.35 - Phase I1a): one of the order's e-mails, kept with them as they are
 * (StoreOrderMailer queues it and marks it sent), its return named in the
 * job's details. Received: what they asked to return, why, what they would
 * like and their comments; approved: what to send back and the business's
 * instructions; rejected: the business's reason; (Phase I1b) received, the
 * day it came; cancelled, with the business's reason, or withdrawn by the
 * customer. With the order's page where there is a link to it - the one they
 * asked from, or their account's.
 */
class StoreReturnMailer
{
    public function __construct(
        protected EcommerceReturnRepository $returns,
    ) {}

    /** Sends $email - a return update of its order's - about the return in $details, with $link. */
    public function send(EcommerceOrderEmail $email, ?string $link, array $details): void
    {
        $return = $this->returns->findForEmail((int) ($details['return'] ?? 0)) ?? throw new \RuntimeException('The return of a return update was not found.');
        $order  = $return->order;
        $store  = $order->storefront;
        $format = new DocumentFormat($order->workspace->date_format ?? 'd M Y', $order->workspace->number_format ?? 'comma_dot');

        Mail::to($email->to)->send(new StoreReturnMail(
            match ($email->kind) {
                EcommerceOrderEmail::RETURN_APPROVED  => "Your return {$return->number} is approved",
                EcommerceOrderEmail::RETURN_REJECTED  => "Your return request {$return->number} was not accepted",
                // Phase I1b.
                EcommerceOrderEmail::RETURN_RECEIVED  => "We have received your return {$return->number}",
                EcommerceOrderEmail::RETURN_CANCELLED => $return->withdrawn() ? "You withdrew your return request {$return->number}" : "Your return {$return->number} is cancelled",
                default                               => "We have your return request {$return->number} for order {$order->number}",
            },
            $store->name,
            $store->support_email,
            $store->support_phone,
            [
                'kind'         => $email->kind,
                'customer'     => $order->customer['name'] ?? '',
                'number'       => $return->number,
                'order'        => $order->number,
                'lines'        => $return->lines->map(fn (EcommerceReturnLine $line) => [
                    'quantity' => $format->quantity((string) $line->quantity),
                    'title'    => $line->title,
                    // Phase I1b: a product that did not come back, in the e-mail saying the rest did.
                    'missing'  => $email->kind === EcommerceOrderEmail::RETURN_RECEIVED && $line->condition === EcommerceReturn::NOT_RETURNED,
                ])->all(),
                'reason'       => EcommerceReturn::REASON_WORDS[$return->reason] ?? $return->reason,
                'resolution'   => EcommerceReturn::RESOLUTION_WORDS[$return->resolution] ?? $return->resolution,
                'comments'     => $return->comments,
                'instructions' => $return->instructions,
                'rejection'    => $return->rejection_reason,
                // Phase I1b: the day it came; why the business cancelled it - none when its customer withdrew it.
                'received_on'  => $return->received_on ? $format->date($return->received_on->toDateString()) : null,
                'cancelled'    => $return->cancel_reason,
                'link'         => $link,
            ],
        ));
    }
}
