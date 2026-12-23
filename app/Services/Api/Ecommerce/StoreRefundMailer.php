<?php

namespace App\Services\Api\Ecommerce;

use App\Mail\StoreRefundMail;
use App\Models\User\EcommerceOrderEmail;
use App\Models\User\EcommerceOrderLine;
use App\Models\User\EcommerceRefund;
use App\Models\User\SalesDocumentLine;
use App\Repositories\User\EcommerceRefundRepository;
use App\Services\Documents\DocumentFormat;
use App\Support\EmailSentence;
use App\Support\StoreLanguage;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * A refund made to an online order's customer (Doc 19 sections 19.33 and
 * 19.35 - Phase I2a, "refund completed"): one of the order's e-mails, kept
 * with them as they are (StoreOrderMailer queues it and marks it sent), its
 * refund named in the job's details. What was refunded - its credit note's
 * lines - what went back and by which method, and what is kept as their
 * credit; the return it refunds, where it came from one; with their
 * account's page of the order where it has one. Never the business's reason.
 * In the language the store speaks as it is written (section 19.4:
 * StoreOrderMailer).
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
        $format = DocumentFormat::spoken($order->workspace);

        Mail::to($email->to)->locale(StoreLanguage::current())->send(new StoreRefundMail(
            __('Your refund for order :number', ['number' => $order->number]),
            $store->name,
            $store->support_email,
            $store->support_phone,
            [
                'customer' => $order->customer['name'] ?? '',
                'lead'     => $this->lead($refund, $format),
                'lines'    => $refund->creditNote->lines->map(fn (SalesDocumentLine $line) => ['quantity' => $format->quantity((string) $line->quantity), 'title' => $this->titleOf($line)])->all(),
                'went'     => $this->went($refund, $format),
                'link'     => $link,
                'words'    => EmailSentence::own($words),
            ],
        ));
    }

    /** $line as its customer reads it: a product by its name, the delivery - named in English on the invoice - in their language. */
    private function titleOf(SalesDocumentLine $line): string
    {
        return $line->item_id === null && str_starts_with($line->name, EcommerceOrderLine::SHIPPING_NAME)
            ? __('Shipping: :name', ['name' => Str::after($line->name, EcommerceOrderLine::SHIPPING_NAME)])
            : EmailSentence::own($line->name);
    }

    /** What $refund was of, before its products (EmailSentence). */
    private function lead(EcommerceRefund $refund, DocumentFormat $format): string
    {
        $with = ['amount' => EmailSentence::bold($format->money((string) $refund->total, $refund->currency)), 'order' => EmailSentence::bold($refund->order->number)];

        return $refund->return
            ? __('We have refunded :amount of your order :order for your return :return. It covers:', [...$with, 'return' => EmailSentence::bold($refund->return->number)])
            : __('We have refunded :amount of your order :order. It covers:', $with);
    }

    /**
     * Where $refund went, a sentence each (EmailSentence): what is paid back;
     * (Doc 21 Phase H2e) what went back to the gift cards that paid it, and to
     * which; what is kept as their credit; and what the credit took off what
     * the order still owed.
     *
     * @return list<string>
     */
    private function went(EcommerceRefund $refund, DocumentFormat $format): array
    {
        $cards = array_map(fn (array $card) => '••••'.$card['last4'], $refund->gift_cards ?? []);
        $owed  = bcsub(bcsub(bcsub((string) $refund->total, (string) $refund->refunded, 2), (string) $refund->kept, 2), (string) $refund->gift_card_refunded, 2);
        $said  = fn (string $amount, \Closure $words) => bccomp($amount, '0', 2) > 0 ? $words(['amount' => EmailSentence::bold($format->money($amount, $refund->currency))]) : null;

        return array_values(array_filter([
            $said((string) $refund->refunded, fn (array $with) => $refund->method_name
                ? __(':amount is paid back to you by :method. It may take a few days to reach you.', [...$with, 'method' => $refund->method_name])
                : __(':amount is paid back to you. It may take a few days to reach you.', $with)),
            $said((string) $refund->gift_card_refunded, fn (array $with) => count($cards) > 1
                ? __(':amount is back on your gift cards :cards.', [...$with, 'cards' => implode(', ', array_map(EmailSentence::code(...), $cards))])
                : __(':amount is back on your gift card :card.', [...$with, 'card' => EmailSentence::code($cards[0] ?? '')])),
            $said((string) $refund->kept, fn (array $with) => __(':amount is kept as credit with us: ask us to take it off your next order.', $with)),
            $said($owed, fn (array $with) => __(':amount is taken off what your order still owed.', $with)),
        ]));
    }
}
