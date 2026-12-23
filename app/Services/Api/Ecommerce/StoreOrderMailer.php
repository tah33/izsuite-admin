<?php

namespace App\Services\Api\Ecommerce;

use App\Jobs\SendStoreOrderEmail;
use App\Mail\StoreOrderMail;
use App\Models\User\EcommerceOrder;
use App\Models\User\EcommerceOrderEmail;
use App\Models\User\EcommerceOrderLine;
use App\Models\User\EcommerceOrderDelivery;
use App\Models\User\LoyaltyGiftCard;
use App\Repositories\User\EcommerceFulfilmentRepository;
use App\Repositories\User\EcommerceOrderDeliveryRepository;
use App\Repositories\User\EcommerceOrderRepository;
use App\Repositories\User\EcommerceSettingRepository;
use App\Repositories\User\LoyaltyGiftCardRepository;
use App\Services\Documents\DocumentFormat;
use App\Services\Shared\BusinessCalendar;
use App\Support\AddressFormat;
use App\Support\Countries;
use App\Support\EmailSentence;
use App\Support\StoreLanguage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

/**
 * An online order's e-mails to its customer (Doc 19 section 19.35 - Phase
 * D5): each kept with the order - its kind, to whom, and whether it was sent
 * or failed, so its history stays with it - and sent through the queue once
 * the order is saved. D5 sends the first, Order Received, with the order's
 * own page; F2 Order Confirmed, with its invoice's secure link; F3 Payment
 * Received and Payment Failed, with the invoice's link once it has one; F4
 * Order Cancelled, with none, and never why; F6a a Payment Link, with the
 * link's own page; G1 a shipment On Its Way, with its tracking link, Ready to
 * Collect, and Delivered (or collected); G3a Digital Products Delivered, with
 * their keys, links and notes, and a Service Performed. Phase I1a's return
 * updates - received, approved, rejected - are written by StoreReturnMailer,
 * and Phase I2a's refunds by StoreRefundMailer, kept and sent here as any
 * other. From Phase I5 each shows the business's own words for its kind, and
 * one it stopped sending (Settings → eCommerce) is neither sent nor kept.
 * Doc 21 Phase H2j's Gift Cards Delivered gives each gift card it sold with
 * its whole code, read as it goes - none left standing, and it is not sent.
 *
 * From section 19.4 each is in its customer's language: the one their account
 * chose, else the one they ordered in (StorefrontLanguages). What the
 * business wrote - its products, its ways to deliver and pay, its own words -
 * is as it wrote it.
 */
class StoreOrderMailer
{
    public function __construct(
        protected EcommerceOrderRepository $orders,
        protected BusinessCalendar $calendar,
        protected EcommerceFulfilmentRepository $fulfilments,
        protected EcommerceOrderDeliveryRepository $deliveries,
        protected EcommerceSettingRepository $settings,
        protected StoreReturnMailer $returnMails,
        protected StoreRefundMailer $refundMails,
        protected LoyaltyGiftCardRepository $giftCards,
        protected StorefrontLanguages $languages,
        protected StoreOrderEmailWords $emailWords,
    ) {}

    /**
     * $order's e-mail of $kind, kept as queued and sent once the order is
     * saved - with $link: its own page, or its invoice once it has one (none
     * for a payment failed before), or a payment link's page - and, for a
     * payment's (Phase F3), its $details: the amount and reference received,
     * and what is left to pay; for a payment link's (Phase F6a), the amount it
     * asks, when it expires and its methods' names.
     */
    public function queue(EcommerceOrder $order, string $kind, ?string $link, array $details = []): ?EcommerceOrderEmail
    {
        // Phase I5: one the business stopped sending is neither sent nor kept.
        if (! $this->settings->forWorkspace($order->workspace)->sendsEmail($kind)) {
            return null;
        }

        $email = $this->orders->addEmail($order, ['kind' => $kind, 'to' => $order->customer['email'], 'status' => EcommerceOrderEmail::QUEUED]);

        SendStoreOrderEmail::dispatch($email->id, $link, $details)->afterCommit();

        return $email;
    }

    /** Sends the e-mail $emailId, the queue job's work, and marks it sent. */
    public function deliver(int $emailId, ?string $link, array $details = []): void
    {
        $email = $this->orders->findEmail($emailId);

        if (! $email || $email->status === EcommerceOrderEmail::SENT) {
            return;
        }

        $order = $email->order;

        StoreLanguage::speak(
            $this->languages->toWriteIn($order->storefront, $order->customerAccount, $order->language),
            fn () => $this->send($email, $link, $details),
        );
    }

    /** $email written and sent, in the language the store speaks now, and marked sent. */
    private function send(EcommerceOrderEmail $email, ?string $link, array $details): void
    {
        // Phase I5: the business's own words for its kind, as they are when it goes.
        $words = $this->settings->forWorkspace($email->order->workspace)->emailWords($email->kind);

        // Phase I1a: a return update, written apart - its return in $details; (Phase I2a) a refund likewise.
        if (in_array($email->kind, [...EcommerceOrderEmail::RETURN_KINDS, EcommerceOrderEmail::REFUND_COMPLETED], true)) {
            $email->kind === EcommerceOrderEmail::REFUND_COMPLETED ? $this->refundMails->send($email, $link, $details, $words) : $this->returnMails->send($email, $link, $details, $words);
            $this->orders->updateEmail($email, ['status' => EcommerceOrderEmail::SENT, 'sent_at' => now(), 'error' => null]);

            return;
        }

        $order = $email->order;
        // Doc 21 Phase H2j: its gift cards with their codes, read as it goes - each taken back meanwhile left out.
        $cards = $email->kind === EcommerceOrderEmail::GIFT_CARDS_DELIVERED ? $this->giftCards->soldWithCodes($order->workspace_id, $details['cards'] ?? []) : null;

        if ($cards !== null && $cards->isEmpty()) {
            $this->orders->updateEmail($email, ['status' => EcommerceOrderEmail::FAILED, 'error' => 'Its gift cards were taken back before it was sent.']);

            return;
        }

        $shown = [
            ...$this->shown($order, $link, $email->kind, $details),
            ...$this->fulfilled($order, $email->kind, $details),
            ...$this->delivered($order, $email->kind, $details),
            ...$this->gifted($order, $cards),
            'kind'    => $email->kind,
            'invoice' => $order->invoice?->number,
            'words'   => EmailSentence::own($words),
        ];

        Mail::to($email->to)->locale(StoreLanguage::current())->send(new StoreOrderMail(
            $this->emailWords->subject($order, $email->kind, $details, $cards?->count() ?? 0),
            $order->storefront->name,
            $order->storefront->support_email,
            $order->storefront->support_phone,
            [...$shown, 'lead' => $this->emailWords->lead($order, $email->kind, $shown), 'button' => $this->emailWords->button($email->kind)],
        ));

        $this->orders->updateEmail($email, ['status' => EcommerceOrderEmail::SENT, 'sent_at' => now(), 'error' => null]);
    }

    /** The e-mail $emailId as failed, after its last try. */
    public function failed(int $emailId, ?\Throwable $exception): void
    {
        $email = $this->orders->findEmail($emailId);

        if ($email && $email->status !== EcommerceOrderEmail::SENT) {
            $this->orders->updateEmail($email, ['status' => EcommerceOrderEmail::FAILED, 'error' => mb_substr($exception?->getMessage() ?? 'Not sent.', 0, 500)]);
        }
    }

    /** $order as its e-mail of $kind shows it, in its business's formats. */
    private function shown(EcommerceOrder $order, ?string $link, string $kind, array $details): array
    {
        $workspace = $order->workspace;
        $format    = DocumentFormat::spoken($workspace);
        $money     = fn ($amount) => $format->money((string) $amount, $order->currency);
        $delivery  = $order->delivery_snapshot ?? [];
        $payment   = $order->payment_snapshot ?? [];
        $settled   = $kind === EcommerceOrderEmail::PAYMENT_RECEIVED && bccomp((string) ($details['balance'] ?? '0'), '0', 2) <= 0;
        // Phase F4: a cancelled order is neither sent nor paid.
        $cancelled = $kind === EcommerceOrderEmail::ORDER_CANCELLED;
        // Phase F6a: a payment link - what it asks, the business's last day it works, and its methods.
        $linked    = $kind === EcommerceOrderEmail::PAYMENT_LINK;
        $until     = $linked ? $format->date(CarbonImmutable::parse($details['expires'])->setTimezone($this->calendar->timezone($workspace))->toDateString()) : null;

        return [
            // Phase F3: a payment received - how much, and its reference. Phase F6a: what a link asks, and until when.
            'paid'           => ! $linked && isset($details['amount']) ? $money($details['amount']) : null,
            'reference'      => $details['reference'] ?? null,
            'asked'          => $linked ? $money($details['amount']) : null,
            'until'          => $until,
            'number'         => $order->number,
            'customer'       => $order->customer['name'],
            'placed_on'      => $format->date($order->placed_at?->setTimezone($this->calendar->timezone($workspace))->toDateString()),
            'lines'          => $order->lines->where('kind', EcommerceOrderLine::PRODUCT)->map(fn (EcommerceOrderLine $line) => [
                'quantity' => $format->quantity((string) $line->quantity),
                'title'    => EmailSentence::own($line->title),
                'options'  => implode(', ', array_column($line->options ?? [], 'value')),
                'amount'   => $money($line->shown_amount ?? $line->amount),
            ])->values()->all(),
            'totals'         => array_filter([
                __('Products')                                                => $money($order->subtotal),
                __('Delivery')                                                => $order->delivery === EcommerceOrder::SHIPPING ? (($delivery['quoted'] ?? false) ? __('Quoted later') : $money($order->shipping_total)) : null,
                ...$this->discountRows($order, $money),
                ($order->prices_include_tax ? __('Of which tax') : __('Tax')) => $order->prices_include_tax === null ? null : $money($order->tax_total),
                __('Total')                                                   => $money($order->grand_total),
                // Doc 21 Phase H2e: what its gift cards paid as it was placed.
                __('Paid by Gift Card')                                       => bccomp((string) $order->gift_card_amount, '0', 2) > 0 ? '−'.$money($order->gift_card_amount) : null,
            ]),
            'delivery_title' => match ($order->delivery) {
                EcommerceOrder::SHIPPING => __('Delivery: :name', ['name' => $delivery['name'] ?? '']),
                EcommerceOrder::PICKUP   => __('Collect it at :place', ['place' => $delivery['name'] ?? __('the shop')]),
                default                  => __('Delivery'),
            },
            'delivery'       => match (true) {
                $cancelled && $order->delivery === EcommerceOrder::SHIPPING => __('It will not be sent.'),
                $cancelled && $order->delivery === EcommerceOrder::PICKUP   => __('It will not be ready to collect.'),
                $order->delivery === EcommerceOrder::SHIPPING               => implode("\n", array_filter([$this->address($order->shipping_address), ($delivery['quoted'] ?? false) ? __('We tell you its price before it ships.') : null])),
                $order->delivery === EcommerceOrder::PICKUP                 => implode("\n", array_filter([isset($delivery['ready_within']) ? EmailSentence::own($delivery['ready_within']) : __('We tell you when it is ready.'), EmailSentence::own($delivery['instructions'] ?? null)])),
                default                                                     => __('There is nothing to deliver.'),
            },
            'payment'        => match (true) {
                $linked                                                                  => implode(' '.__('or').' ', $details['methods'] ?? []),
                ($payment['type'] ?? null) === EcommerceOrder::GIFT_CARD_PAYMENT['type'] => __('Gift card'),
                default                                                                  => $payment['name'] ?? '',
            },
            'payment_note'   => match ($kind) {
                // A link: each method's instructions are on its page.
                EcommerceOrderEmail::PAYMENT_LINK     => __("Pay :amount by :date, with your order number, :number, as the payment's reference: the link below shows how.", ['amount' => $money($details['amount']), 'date' => $until, 'number' => $order->number]),
                EcommerceOrderEmail::PAYMENT_RECEIVED => $settled ? __('Nothing is left to pay.') : __(':amount is still to pay.', ['amount' => $money($details['balance'])]),
                // Failed: what is owed, to pay again - not the reference that did not match.
                EcommerceOrderEmail::PAYMENT_FAILED   => $this->howToPay($order, $money($details['balance'] ?? $order->leftToPay()), null),
                // Cancelled: nothing to pay - and, the customer saying they paid, the business is in touch.
                // Doc 21 Phase H2e: what its gift cards paid back on them.
                EcommerceOrderEmail::ORDER_CANCELLED  => (in_array($order->payment_status, [EcommerceOrder::PAYMENT_PENDING, EcommerceOrder::PAYMENT_FAILED], true)
                    ? __('If you have paid for it, we will be in touch about your money.')
                    : __('There is nothing to pay for it.')).(bccomp((string) $order->gift_card_amount, '0', 2) > 0 ? ' '.__('What your gift cards paid is back on them.') : ''),
                // Doc 21 Phase H2e: what is left once its gift cards paid.
                default                               => $this->howToPay($order, $money($order->leftToPay()), $order->payment_reference),
            },
            'instructions'   => $settled || $cancelled || $linked ? null : EmailSentence::own($payment['instructions'] ?? null),
            'link'           => $link,
        ];
    }

    /**
     * Phase G1: what a shipment's, readiness's or delivery's e-mail shows
     * over the order's - the shipment's own products, without prices; its
     * carrier and tracking; where to collect it; the day it arrived - and its
     * payment only while the order owes it before it reaches them (cash on
     * delivery, paying on pickup). Nothing for other e-mails.
     */
    private function fulfilled(EcommerceOrder $order, string $kind, array $details): array
    {
        if (! in_array($kind, [EcommerceOrderEmail::ORDER_SHIPPED, EcommerceOrderEmail::ORDER_READY, EcommerceOrderEmail::ORDER_DELIVERED], true)) {
            return [];
        }

        $format     = DocumentFormat::spoken($order->workspace);
        $fulfilment = isset($details['fulfilment']) ? $this->fulfilments->find((int) $details['fulfilment']) : null;
        $place      = $order->delivery_snapshot['name'] ?? $fulfilment?->location?->name ?? __('the shop');
        $owing      = $kind !== EcommerceOrderEmail::ORDER_DELIVERED && $order->payment_status !== EcommerceOrder::PAID;
        $completed  = $fulfilment?->completed_on ? $format->date($fulfilment->completed_on->toDateString()) : null;

        return [
            'rest'           => (bool) ($details['rest'] ?? false),
            'place'          => $place,
            'completed_on'   => $completed,
            ...($fulfilment ? [
                'lines'  => $fulfilment->lines->map(fn ($line) => [
                    'quantity' => $format->quantity((string) $line->quantity),
                    'title'    => EmailSentence::own($line->orderLine?->title),
                    'options'  => implode(', ', array_column($line->orderLine?->options ?? [], 'value')),
                    'amount'   => '',
                ])->values()->all(),
                'totals' => [],
            ] : []),
            'delivery_title' => match ($kind) {
                EcommerceOrderEmail::ORDER_SHIPPED => $fulfilment?->carrier
                    ? __('Shipment :number, by :carrier', ['number' => $fulfilment->sequence, 'carrier' => $fulfilment->carrier])
                    : __('Shipment :number', ['number' => $fulfilment?->sequence ?? 1]),
                EcommerceOrderEmail::ORDER_READY   => __('Collect it at :place', ['place' => $place]),
                default                            => $order->delivery === EcommerceOrder::PICKUP ? __('Collected') : __('Delivered'),
            },
            'delivery'       => match ($kind) {
                EcommerceOrderEmail::ORDER_SHIPPED => implode("\n", array_filter([$fulfilment?->tracking_number ? __('Tracking number: :number', ['number' => EmailSentence::code($fulfilment->tracking_number)]) : null, $this->address($order->shipping_address)])),
                EcommerceOrderEmail::ORDER_READY   => implode("\n", array_filter([__('It is ready now.'), EmailSentence::own($order->delivery_snapshot['instructions'] ?? null)])),
                default                            => $completed ? __('On :date.', ['date' => $completed]) : '',
            },
            'payment_shown'  => $owing,
            'instructions'   => null,
        ];
    }

    /**
     * Phase G3a: what a digital delivery's or a performed service's e-mail
     * shows over the order's - the products delivered, without prices, each
     * with what reaches the customer (a download waiting on their order page,
     * its license keys, the note, its item's instructions - an external
     * link's address among them); or the service, its day and the note - and,
     * for a service, its payment while the order owes it. Nothing for other
     * e-mails.
     */
    private function delivered(EcommerceOrder $order, string $kind, array $details): array
    {
        if (! in_array($kind, [EcommerceOrderEmail::DIGITAL_DELIVERED, EcommerceOrderEmail::SERVICE_PERFORMED], true)) {
            return [];
        }

        $workspace  = $order->workspace;
        $format     = DocumentFormat::spoken($workspace);
        $deliveries = $this->deliveries->ofOrder($order);
        $service    = $kind === EcommerceOrderEmail::SERVICE_PERFORMED;
        $lines      = $order->lines->whereIn('id', $service ? [$details['line'] ?? 0] : ($details['lines'] ?? []))->values();
        $performed  = $service ? $deliveries->get($lines->first()?->id)?->performed_on : null;
        $day        = $performed ? $format->date($performed->toDateString()) : null;
        // Phase G3b: a download's terms in words - signed in where the settings ask, until its last day, so many times a file.
        $account    = $this->settings->forWorkspace($workspace)->downloads_need_account;
        $terms      = fn (EcommerceOrderDelivery $delivery) => implode(' ', array_filter([
            $account ? __('Sign in to your account to download it.') : null,
            $delivery->expires_at ? __('You can download it until :date.', ['date' => $format->date($delivery->expires_at->copy()->setTimezone($this->calendar->timezone($workspace))->toDateString())]) : null,
            $delivery->download_limit ? trans_choice('Each file can be downloaded once.|Each file can be downloaded :count times.', $delivery->download_limit) : null,
        ]));

        return [
            'lines'          => $lines->map(fn (EcommerceOrderLine $line) => [
                'quantity' => $format->quantity((string) $line->quantity),
                'title'    => EmailSentence::own($line->title),
                'options'  => implode(', ', array_column($line->options ?? [], 'value')),
                'amount'   => '',
            ])->all(),
            'totals'         => [],
            'performed_on'   => $day,
            'delivery_title' => $service ? __('Performed on :date', ['date' => $day]) : ($lines->count() > 1 ? __('How you get them') : __('How you get it')),
            'delivery'       => $service
                ? (string) EmailSentence::own($deliveries->get($lines->first()?->id)?->note)
                : implode("\n\n", $lines->map(fn (EcommerceOrderLine $line) => $this->handedOver($line, $deliveries->get($line->id), $terms))->all()),
            'payment_shown'  => $service && $order->payment_status !== EcommerceOrder::PAID,
            'instructions'   => null,
        ];
    }

    /**
     * Doc 21 Phase H2j: what a gift card e-mail shows over the order's - the
     * gift cards bought, without prices, and each card given: its number,
     * value and whole code, then how to keep it - no payment. Nothing for
     * other e-mails.
     */
    private function gifted(EcommerceOrder $order, ?Collection $cards): array
    {
        if ($cards === null) {
            return [];
        }

        $format = DocumentFormat::spoken($order->workspace);
        $many   = $cards->count() > 1;

        return [
            'lines'          => $order->lines->filter(fn (EcommerceOrderLine $line) => $line->kind === EcommerceOrderLine::PRODUCT && $line->isGiftCard())->map(fn (EcommerceOrderLine $line) => [
                'quantity' => $format->quantity((string) $line->quantity),
                'title'    => EmailSentence::own($line->title),
                'options'  => implode(', ', array_column($line->options ?? [], 'value')),
                'amount'   => '',
            ])->values()->all(),
            'totals'         => [],
            'cards'          => $cards->count(),
            'delivery_title' => $many ? __('Your gift cards') : __('Your gift card'),
            'delivery'       => implode("\n\n", [
                ...$cards->map(fn (LoyaltyGiftCard $card) => __('Gift card :number, worth :amount', ['number' => $card->number, 'amount' => $format->money((string) $card->initial_value, $card->currency)])
                    ."\n".__('Code: :code', ['code' => EmailSentence::code(LoyaltyGiftCard::written($card->code))]))->all(),
                $many ? __('Give a code when you pay with its card. Keep the codes safe: whoever has one can spend its card.') : __('Give the code when you pay with the card. Keep it safe: whoever has it can spend the card.'),
            ]),
            'payment_shown'  => false,
            'instructions'   => null,
        ];
    }

    /** Phase G3a: what a delivered digital product gives its customer, in words - nothing once its access is revoked; (G3b) a download's $terms. */
    private function handedOver(EcommerceOrderLine $line, ?EcommerceOrderDelivery $delivery, \Closure $terms): string
    {
        $with = ['product' => EmailSentence::own($line->title)];

        if ($delivery?->status !== EcommerceOrderDelivery::DELIVERED) {
            return __(':product: no longer available.', $with);
        }

        $keys = $delivery->license_keys ?? [];

        return implode("\n", array_filter([
            match ($delivery->method) {
                EcommerceOrderDelivery::DOWNLOAD    => trim(__(":product: ready to download from your order's page.", $with).' '.$terms($delivery)),
                EcommerceOrderDelivery::LICENSE_KEY => (count($keys) > 1 ? __(':product - your license keys:', $with) : __(':product - your license key:', $with))."\n".implode("\n", array_map(EmailSentence::code(...), $keys)),
                default                             => __(':product:', $with),
            },
            EmailSentence::own($delivery->note),
            EmailSentence::own($line->item?->delivery_instructions),
        ]));
    }

    /** How the order is paid: matched by $reference when the customer gave one, else $owed paid ahead, on pickup or on delivery. */
    private function howToPay(EcommerceOrder $order, string $owed, ?string $reference): string
    {
        $type = $order->payment_snapshot['type'] ?? null;

        return match (true) {
            // Doc 21 Phase H2e: paid by its gift cards in full.
            $type === EcommerceOrder::GIFT_CARD_PAYMENT['type']                             => __('Your gift cards pay for it: nothing is left to pay.'),
            in_array($type, ['bank_transfer', 'mobile_money'], true) && $reference !== null => __('We will match your payment, reference :reference, and confirm it.', ['reference' => EmailSentence::code($reference)]),
            in_array($type, ['bank_transfer', 'mobile_money'], true)                       => __("Pay :amount, with your order number, :number, as the payment's reference.", ['amount' => $owed, 'number' => $order->number]),
            $type === 'pay_on_pickup'                                                       => __('You pay :amount when you collect it.', ['amount' => $owed]),
            default                                                                         => __('You pay :amount on delivery.', ['amount' => $owed]),
        };
    }

    /**
     * The totals' discount rows: Phase F5b's discount the business gave -
     * never why - or (Phases H1 and H2a) each discount the order took, by its
     * name, a code's with its code, while its discount is theirs.
     *
     * @return array<string, ?string>
     */
    private function discountRows(EcommerceOrder $order, \Closure $money): array
    {
        if (bccomp((string) $order->discount_total, '0', 2) <= 0) {
            return [];
        }

        $rows = [];

        foreach ($order->promotionsShown() as $promotion) {
            $label = $promotion['name'].($promotion['code'] ? " ({$promotion['code']})" : '');

            // Two of one name stay two rows.
            while (array_key_exists($label, $rows)) {
                $label .= ' ';
            }

            $rows[$label] = '−'.$money($promotion['off']);
        }

        return $rows ?: [__('Discount') => '−'.$money($order->discount_total)];
    }

    /** An address on one line per part, as its country writes it. */
    private function address(?array $address): string
    {
        return $address ? EmailSentence::own(implode("\n", AddressFormat::lines(Countries::addressFormat($address['country'] ?? null), [
            'line1' => $address['line1'] ?? null, 'line2' => $address['line2'] ?? null, 'city' => $address['city'] ?? null,
            'region' => $address['region'] ?? null, 'postal' => $address['postal_code'] ?? null, 'country' => StoreLanguage::country($address['country'] ?? null),
        ]))) : '';
    }
}
