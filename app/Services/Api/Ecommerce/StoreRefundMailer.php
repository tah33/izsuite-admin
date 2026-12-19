<?php

namespace App\Services\Api\Ecommerce;

use App\Mail\StoreRefundMail;
use App\Models\User\EcommerceOrderEmail;
use App\Models\User\SalesDocumentLine;
use App\Repositories\User\EcommerceRefundRepository;
use App\Services\Documents\DocumentFormat;
use Illuminate\Support\Facades\Mail;

/**
 * A refund made to an online order's customer (Doc 19 sections 19.33 and
 * 19.35 - Phase I2a, "refund completed"): one of the order's e-mails, kept
 * with them as they are (StoreOrderMailer queues it and marks it sent), its
 * refund named in the job's details. What was refunded - its credit note's
 * lines - what went back and by which method, and what is kept as their
 * credit; the return it refunds, where it came from one; with their
 * account's page of the order where it has one. Never the business's reason.
 */
class StoreRefundMailer
{
    public function __construct(
        protected EcommerceRefundRepository $refunds,
    ) {}

    /** Sends $email - a refund of its order's - about the refund in $details, with $link and (Phase I5) the business's own $words. */
    public function send(EcommerceOrderEmail $email, ?string $link, array $details, ?string $words = null): void
    {
        $refund = $this->refunds->findForEmail((int) ($details['refund'] ?? 0)) ?? throw new \RuntimeException('The refund of a refund e-mail was not found.');
        $order  = $refund->order;
        $store  = $order->storefront;
        $format = new DocumentFormat($order->workspace->date_format ?? 'd M Y', $order->workspace->number_format ?? 'comma_dot');
        $money  = fn (string $amount) => bccomp($amount, '0', 2) > 0 ? $format->money($amount, $refund->currency) : null;

        Mail::to($email->to)->send(new StoreRefundMail(
            "Your refund for order {$order->number}",
            $store->name,
            $store->support_email,
            $store->support_phone,
            [
                'customer' => $order->customer['name'] ?? '',
                'order'    => $order->number,
                'return'   => $refund->return?->number,
                'lines'    => $refund->creditNote->lines->map(fn (SalesDocumentLine $line) => ['quantity' => $format->quantity((string) $line->quantity), 'title' => $line->name])->all(),
                'total'    => $format->money((string) $refund->total, $refund->currency),
                'refunded' => $money((string) $refund->refunded),
                // Doc 21 Phase H2e: what went back to the gift cards that paid it, and to which.
                'gift_cards' => $money((string) $refund->gift_card_refunded),
                'cards'    => implode(', ', array_map(fn (array $card) => '••••'.$card['last4'], $refund->gift_cards ?? [])),
                'method'   => $refund->method_name,
                'kept'     => $money((string) $refund->kept),
                // What the credit took off what the order still owed.
                'owed'     => $money(bcsub(bcsub(bcsub((string) $refund->total, (string) $refund->refunded, 2), (string) $refund->kept, 2), (string) $refund->gift_card_refunded, 2)),
                'link'     => $link,
                'words'    => $words,
            ],
        ));
    }
}
