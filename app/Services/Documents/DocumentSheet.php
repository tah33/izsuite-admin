<?php

namespace App\Services\Documents;

use App\Enums\DocumentType;
use App\Enums\SalesDocumentStatus;
use App\Models\User\Item;
use App\Models\User\Purchase;
use App\Models\User\PurchaseLine;
use App\Models\User\SalesDocument;
use App\Models\User\SalesDocumentLine;
use App\Models\User\SalesPayment;
use App\Support\Decimal;
use App\Support\RichText;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * What a document's sheet says, worked out for the views to lay out: the
 * facts beside the customer, the line columns worth showing, the lines, the
 * totals and the texts - each as the template asks.
 *
 * A column only shows when its template keeps it and a line uses it: a
 * document without tax shows no tax column and no zero tax (Doc 06 section
 * 16). An issued invoice shows what settled it and what it still owes. A
 * purchase's lines are laid out the same way (see PurchaseSheet).
 */
class DocumentSheet
{
    public function __construct(
        protected PaymentDetails $paymentDetails,
    ) {}

    /**
     * The facts beside the customer (Doc 06 section 6): its dates, what it
     * credits, its references and location as the template keeps them, its
     * currency - always, as an amount's symbol can stand for more than one -
     * and the rate of a foreign currency.
     *
     * @return list<array{0: string, 1: string}>
     */
    public function facts(SalesDocument $document, DocumentFormat $format, array $template, string $baseCurrency): array
    {
        $visible = $template['visible_fields'] ?? [];

        return array_values(array_filter([
            ['Date', $format->date($document->document_date)],
            $document->due_date ? ['Due Date', $format->date($document->due_date)] : null,
            $document->expiry_date ? ['Valid Until', $format->date($document->expiry_date)] : null,
            // A sales order's terms for its invoices (Doc 16 Phase B).
            $document->type === DocumentType::SalesOrder && $document->payment_terms !== null ? ['Payment Terms', $document->payment_terms === 0 ? 'Due on Receipt' : "{$document->payment_terms} days"] : null,
            $document->type === DocumentType::CreditNote && $document->source ? ['Invoice', (string) $document->source->number] : null,
            // An invoice made from a sales order names it (Doc 16 Phase B2).
            $document->type === DocumentType::Invoice && $document->source?->type === DocumentType::SalesOrder ? ['Order', (string) $document->source->number] : null,
            // A POS sale's formal invoice names its receipt (Doc 18 Phase D4).
            $document->type === DocumentType::Invoice && $document->posOrder && $document->posOrder->number !== $document->number ? ['POS Receipt', (string) $document->posOrder->number] : null,
            in_array('references', $visible, true) && $document->customer_reference ? ['Your Reference', $document->customer_reference] : null,
            in_array('references', $visible, true) && $document->sales_reference ? ['Our Reference', $document->sales_reference] : null,
            in_array('location', $visible, true) && $document->location ? ['Location', $document->location->name] : null,
            // The full Sales app's (Doc 16 Phase A), where the document gives them.
            $document->salesperson ? ['Salesperson', $document->salesperson->name] : null,
            $document->expected_delivery_date ? ['Expected Delivery', $format->date($document->expected_delivery_date)] : null,
            $document->shipping_method ? ['Shipping Method', $document->shipping_method] : null,
            $document->shipping_terms ? ['Shipping Terms', $document->shipping_terms] : null,
            ['Currency', $document->currency],
            $document->currency !== $baseCurrency
                ? ['Exchange Rate', "1 {$document->currency} = ".$format->quantity((string) $document->exchange_rate)." {$baseCurrency}"]
                : null,
        ]));
    }

    /** @return array{quantity: bool, unit_price: bool, discount: bool, tax: bool} */
    public function columns(SalesDocument|Purchase $document, array $template): array
    {
        $kept = $template['line_columns'] ?? [];

        return [
            'quantity'   => in_array('quantity', $kept, true),
            'unit_price' => in_array('unit_price', $kept, true),
            'discount'   => in_array('discount', $kept, true) && $document->lines->contains(fn (SalesDocumentLine|PurchaseLine $line) => ! Decimal::isZero((string) $line->discount_amount)),
            'tax'        => in_array('tax', $kept, true) && $document->lines->contains(fn (SalesDocumentLine|PurchaseLine $line) => $line->tax_name !== null),
        ];
    }

    public function lines(SalesDocument|Purchase $document, DocumentFormat $format, array $template): array
    {
        $visible = $template['visible_fields'] ?? [];
        $money   = fn ($amount) => $format->money((string) $amount, $document->currency);

        return $document->lines->map(fn (SalesDocumentLine|PurchaseLine $line) => [
            'name'       => $line->name,
            'notes'      => array_values(array_filter([
                in_array('descriptions', $visible, true) ? $line->description : null,
                ...(in_array('components', $visible, true) ? array_map(fn (array $part) => $format->quantity((string) $part['quantity']).' × '.$part['name'], $line->components ?? []) : []),
                ...(in_array('warranty', $visible, true) ? $this->warranties($line->warranty, $format) : []),
            ])),
            'quantity'   => trim($format->quantity((string) $line->quantity).' '.($line->unit ?? '')),
            'unit_price' => $money($line->unit_price),
            'discount'   => Decimal::isZero((string) $line->discount_amount) ? '—' : '−'.$money($line->discount_amount),
            'tax'        => $line->tax_name !== null ? $line->tax_name.' '.$this->rate((string) $line->tax_rate, $line->tax_treatment) : '—',
            'amount'     => $money($line->amount),
        ])->all();
    }

    /**
     * "Warranty: 12 months from the invoice date" for a product, and its terms
     * (Doc 04 section 15); for a combo, the same for each component that has
     * one, by name.
     */
    private function warranties(?array $warranty, DocumentFormat $format): array
    {
        $notes = [];

        foreach (array_is_list($warranty ?? []) ? $warranty ?? [] : [$warranty] as $part) {
            $name    = isset($part['name']) ? "{$part['name']}, " : '';
            $unit    = (int) $part['period'] === 1 ? Str::singular($part['unit']) : $part['unit'];
            $notes[] = "Warranty: {$name}{$part['period']} {$unit}{$this->warrantyStart($part, $format)}";
            $notes[] = empty($part['terms']) ? null : 'Warranty terms'.($name ? " for {$part['name']}" : '').": {$part['terms']}";
        }

        return $notes;
    }

    /** When it starts: the day it was activated, once that is entered, else as its item says. */
    private function warrantyStart(array $warranty, DocumentFormat $format): string
    {
        if (! empty($warranty['activated_on'])) {
            return " from {$format->date($warranty['activated_on'])}";
        }

        return match ($warranty['start_rule'] ?? null) {
            'invoice_date'         => ' from the invoice date',
            'delivery_date'        => ' from the delivery date',
            Item::WARRANTY_BY_HAND => ' from the day it is activated',
            default                => '',
        };
    }

    /**
     * The totals under the lines. A quotation's or proforma's tax is an
     * estimate - it is charged when invoiced (Doc 08 section 17).
     *
     * @return list<array{0: string, 1: string, 2: bool}> label, amount, whether it stands out
     */
    public function totals(SalesDocument $document, DocumentFormat $format, string $baseCurrency): array
    {
        $money     = fn ($amount) => $format->money((string) $amount, $document->currency);
        $included  = ($document->price_tax_mode === 'inclusive' ? ' (included)' : '').($document->type->isOffer() ? ' (estimated)' : '');
        $issued    = $document->type === DocumentType::Invoice && $document->status === SalesDocumentStatus::Issued;
        $positive  = fn ($amount) => ! Decimal::isZero((string) $amount);

        $rows = [['Subtotal', $money($document->subtotal), false]];

        // An invoice's coupon (Doc 21 Phase G2a) is a part of its discount: shown on a row of its own.
        // (Doc 21 Phase G3a) So are the loyalty points it spends.
        $coupon = (string) ($document->coupon_discount ?? '0');
        $points = (string) ($document->points_discount ?? '0');
        $own    = bcsub(bcsub((string) $document->discount_total, $coupon, 2), $points, 2);

        if ($positive($own)) {
            $rows[] = ['Discount', '−'.$money($own), false];
        }

        if ($positive($coupon)) {
            $rows[] = [trim('Coupon '.$document->couponRedemption?->code), '−'.$money($coupon), false];
        }

        if ($positive($points)) {
            $rows[] = ['Loyalty Points ('.number_format((int) $document->points_redeemed).')', '−'.$money($points), false];
        }

        foreach ($document->taxes ?? [] as $tax) {
            $rows[] = [$tax['name'].' '.$this->rate((string) $tax['rate'], $tax['treatment']).$included, $money($tax['tax_amount']), false];
        }

        $rows[] = [$document->type === DocumentType::CreditNote ? 'Total Credit' : 'Total', $money($document->grand_total), true];

        if ($issued) {
            foreach ([['Paid', $document->amount_paid, '−'], ['Tax Withheld', $document->withholding_amount, '−'], ['Credit Notes', $document->credited_amount, '−'], ['Gift Cards', $document->gift_card_amount, '−'], ['Refunded', $document->refunded_amount, '+']] as [$label, $amount, $sign]) {
                if ($positive($amount)) {
                    $rows[] = [$label, $sign.$money($amount), false];
                }
            }

            $rows[] = ['Balance Due', $money($document->balance_due), true];
        }

        if ($document->currency !== $baseCurrency) {
            $rows[] = ["Total in {$baseCurrency}", $format->money((string) $document->base_grand_total, $baseCurrency), false];
        }

        return $rows;
    }

    /**
     * The texts under the totals. A proforma or invoice also says how to pay -
     * its own instructions, and the details of the $accounts shown to
     * customers (Doc 05 section 9) - while its template keeps payment
     * instructions.
     *
     * Notes, payment instructions and terms are rich text, so they come as an
     * HtmlString of cleaned HTML; the rest are plain text.
     *
     * @return list<array{0: string, 1: string|HtmlString}> heading, text
     */
    public function texts(SalesDocument $document, array $template, array $accounts = []): array
    {
        $paid = $document->type->isPaidFrom() && ($template['show_payment_instructions'] ?? true);

        return array_values(array_filter([
            $document->type === DocumentType::CreditNote && $document->reason ? ['Reason', $document->reason] : null,
            ($template['show_notes'] ?? true) && $document->notes ? ['Notes', $this->rich($document->notes)] : null,
            $paid && $document->payment_instructions ? ['Payment Instructions', $this->rich($document->payment_instructions)] : null,
            $paid && $accounts ? ['Payment Details', implode("\n\n", array_map(fn (array $account) => $this->paymentDetails->text($account), $accounts))] : null,
            ($template['show_terms'] ?? true) && $document->terms ? ['Terms and Conditions', $this->rich($document->terms)] : null,
        ]));
    }

    private function rich(string $text): HtmlString
    {
        return new HtmlString(RichText::html($text) ?? '');
    }

    /** A receipt's details (Doc 06 section 13): label and value. */
    public function receiptRows(SalesPayment $payment, DocumentFormat $format): array
    {
        $document = $payment->document;

        return array_values(array_filter([
            ['Receipt Number', (string) $payment->number],
            ['Payment Date', $format->date($payment->payment_date)],
            [$document->type->label(), (string) $document->number],
            ['Paid Into', $payment->account->name],
            $payment->method ? ['Payment Method', Str::headline($payment->method)] : null,
            $payment->reference ? ['Reference', $payment->reference] : null,
            $payment->account->currency !== $document->currency ? ['Paid Off the Invoice', $format->money((string) $payment->applied_amount, $document->currency)] : null,
            Decimal::isZero((string) $payment->withholding_amount) ? null : [($payment->withholding_name ?? 'Tax').' Withheld', $format->money((string) $payment->withholding_amount, $document->currency)],
            ['Still to Pay After It', $format->money((string) $payment->balance_after, $document->currency)],
        ]));
    }

    /** "15%" for a charged rate; the treatment's name - "Exempt" - for one that charges nothing. */
    public function rate(string $rate, ?string $treatment): string
    {
        if ($treatment && $treatment !== 'standard') {
            return '('.Str::headline($treatment).')';
        }

        return (str_contains($rate, '.') ? rtrim(rtrim($rate, '0'), '.') : $rate).'%';
    }
}
