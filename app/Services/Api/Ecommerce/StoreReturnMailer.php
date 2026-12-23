<?php

namespace App\Services\Api\Ecommerce;

use App\Mail\StoreReturnMail;
use App\Models\User\EcommerceOrderEmail;
use App\Models\User\EcommerceReturn;
use App\Models\User\EcommerceReturnLine;
use App\Repositories\User\EcommerceReturnRepository;
use App\Services\Documents\DocumentFormat;
use App\Support\EmailSentence;
use App\Support\StoreLanguage;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * A return update to an online order's customer (Doc 19 sections 19.33 and
 * 19.35 - Phase I1a): one of the order's e-mails, kept with them as they are
 * (StoreOrderMailer queues it and marks it sent), its return named in the
 * job's details. Received: what they asked to return, why, what they would
 * like and their comments; approved: what to send back and the business's
 * instructions; rejected: the business's reason; (Phase I1b) received, the
 * day it came; cancelled, with the business's reason, or withdrawn by the
 * customer; (Phase I3) a replacement, or the repaired products, on their way -
 * what came back, the day it went, its carrier and tracking. With the order's
 * page where there is a link to it - the one they asked from, or their
 * account's. In the language the store speaks as it is written (section
 * 19.4: StoreOrderMailer).
 */
class StoreReturnMailer
{
    public function __construct(
        protected EcommerceReturnRepository $returns,
    ) {}

    /** Sends $email - a return update of its order's - about the return in $details, with $link and (Phase I5) the business's own $words. */
    public function send(EcommerceOrderEmail $email, ?string $link, array $details, ?string $words = null): void
    {
        $return = $this->returns->findForEmail((int) ($details['return'] ?? 0)) ?? throw new \RuntimeException('The return of a return update was not found.');
        $order  = $return->order;
        $store  = $order->storefront;
        $format = DocumentFormat::spoken($order->workspace);
        // Phase I3: a replacement or a repair sends what came back - a product not returned is not sent.
        $sent   = in_array($email->kind, [EcommerceOrderEmail::RETURN_REPLACED, EcommerceOrderEmail::RETURN_REPAIRED], true);
        $lines  = $sent ? $return->lines->reject(fn (EcommerceReturnLine $line) => $line->condition === EcommerceReturn::NOT_RETURNED) : $return->lines;

        Mail::to($email->to)->locale(StoreLanguage::current())->send(new StoreReturnMail(
            $this->subject($email->kind, $return),
            $store->name,
            $store->support_email,
            $store->support_phone,
            [
                'kind'         => $email->kind,
                'customer'     => $order->customer['name'] ?? '',
                'number'       => $return->number,
                'order'        => $order->number,
                'lead'         => $this->lead($email->kind, $return, $format),
                'lines'        => $lines->map(fn (EcommerceReturnLine $line) => [
                    'quantity' => $format->quantity((string) $line->quantity),
                    'title'    => EmailSentence::own($line->title),
                    // Phase I1b: a product that did not come back, in the e-mail saying the rest did.
                    'missing'  => $email->kind === EcommerceOrderEmail::RETURN_RECEIVED && $line->condition === EcommerceReturn::NOT_RETURNED,
                ])->values()->all(),
                'reason'       => __(EcommerceReturn::REASON_WORDS[$return->reason] ?? $return->reason),
                'resolution'   => $this->resolution($return),
                'comments'     => EmailSentence::own($return->comments),
                'instructions' => EmailSentence::own($return->instructions),
                // Phase I3: a replacement's or repair's carrier and tracking.
                'carrier'      => $sent ? $return->carrier : null,
                'tracking'     => $sent ? $return->tracking_number : null,
                'tracking_url' => $sent ? $return->tracking_url : null,
                'link'         => $link,
                'words'        => EmailSentence::own($words),
            ],
        ));
    }

    private function subject(string $kind, EcommerceReturn $return): string
    {
        $with = ['number' => $return->number];

        return match ($kind) {
            EcommerceOrderEmail::RETURN_APPROVED  => __('Your return :number is approved', $with),
            EcommerceOrderEmail::RETURN_REJECTED  => __('Your return request :number was not accepted', $with),
            // Phase I1b.
            EcommerceOrderEmail::RETURN_RECEIVED  => __('We have received your return :number', $with),
            EcommerceOrderEmail::RETURN_CANCELLED => $return->withdrawn() ? __('You withdrew your return request :number', $with) : __('Your return :number is cancelled', $with),
            // Phase I3.
            EcommerceOrderEmail::RETURN_REPLACED  => __('Your replacement for return :number is on its way', $with),
            EcommerceOrderEmail::RETURN_REPAIRED  => __('Your repaired products from return :number are on their way', $with),
            default                               => __('We have your return request :number for order :order', [...$with, 'order' => $return->order->number]),
        };
    }

    /**
     * What it says before its products (EmailSentence), by paragraphs - one
     * the business wrote itself, its reason, shown as its own.
     *
     * @return list<array{text: string, written: bool}>
     */
    private function lead(string $kind, EcommerceReturn $return, DocumentFormat $format): array
    {
        $with = ['number' => EmailSentence::bold($return->number), 'order' => EmailSentence::bold($return->order->number)];
        $said = fn (string $text, bool $written = false) => ['text' => $text, 'written' => $written];

        return match ($kind) {
            EcommerceOrderEmail::RETURN_APPROVED  => [$said(__('We have approved your return :number for your order :order. Please send us back:', $with))],
            EcommerceOrderEmail::RETURN_REJECTED  => [
                $said(__('We are sorry: we cannot accept your return request :number for your order :order.', $with)),
                $said((string) EmailSentence::own($return->rejection_reason), true),
                $said(__('You asked to return:')),
            ],
            // Phase I1b: the day it came; why the business cancelled it - none when its customer withdrew it.
            EcommerceOrderEmail::RETURN_RECEIVED  => [$said(__('We received what you sent back for your return :number (order :order) on :date. We will be in touch about what you asked for: :resolution. It was for:', [
                ...$with,
                'date'       => $format->date($return->received_on?->toDateString()),
                'resolution' => Str::lcfirst($this->resolution($return)),
            ]))],
            EcommerceOrderEmail::RETURN_CANCELLED => [
                ...($return->cancel_reason
                    ? [$said(__('We have cancelled your return :number for your order :order.', $with)), $said(EmailSentence::own($return->cancel_reason), true)]
                    : [$said(__('You withdrew your return request :number for your order :order: we will not expect anything back.', $with))]),
                $said(__("You can ask again from your order's page while its days for returns last. It was for:")),
            ],
            // Phase I3: the day a replacement or repair went.
            EcommerceOrderEmail::RETURN_REPLACED  => [$said(__('We have sent you a replacement for your return :number (order :order) on :date, at no charge. On its way to you:', [...$with, 'date' => $format->date($return->sent_on?->toDateString())]))],
            EcommerceOrderEmail::RETURN_REPAIRED  => [$said(__('We have repaired what you sent back for your return :number (order :order) and sent it back to you on :date, at no charge. On its way to you:', [...$with, 'date' => $format->date($return->sent_on?->toDateString())]))],
            default                               => [$said(__('We have your request to return products from your order :order. Its number is :number: we will let you know once we have looked at it. You asked to return:', $with))],
        };
    }

    private function resolution(EcommerceReturn $return): string
    {
        return __(EcommerceReturn::RESOLUTION_WORDS[$return->resolution] ?? $return->resolution);
    }
}
