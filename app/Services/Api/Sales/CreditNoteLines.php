<?php

namespace App\Services\Api\Sales;

use App\Models\User\SalesDocument;
use App\Models\User\SalesDocumentLine;
use App\Repositories\User\SalesDocumentRepository;
use App\Services\Api\Loyalty\LoyaltyGiftCardSales;
use App\Services\Sales\SalesDocumentRules;
use App\Support\Decimal;
use Illuminate\Validation\ValidationException;

/**
 * A credit note's lines, made from its invoice's (Doc 08 section 15, Doc 06
 * section 12): each credits one invoice line - a quantity of it, at its price
 * or less - and keeps that line's item, name, unit and tax as the invoice kept
 * them, so the tax is reversed exactly as it was charged.
 *
 * Discounts are shared out the way they were given: a percentage stays that
 * percentage, an amount is shared by quantity (a line's) or by subtotal (the
 * invoice's own). The credit note keeps its invoice's currency, exchange rate
 * and tax settings, so its totals are worked out like the invoice's were.
 *
 * Nothing is credited twice: a line takes at most what its invoice line
 * amounted to, less what issued credit notes took of it already, and the
 * whole credit note at most what is left to credit of the invoice.
 *
 * A Gift Card line (Doc 21 Phase H2g) is credited by whole cards, at the
 * price it was sold for, and never for a card that has been used: each card
 * credited is taken back.
 */
class CreditNoteLines
{
    public function __construct(
        protected SalesDocumentRepository $salesDocumentRepository,
        protected SalesDocumentService $salesDocumentService,
        protected SalesDocumentRules $salesDocumentRules,
        protected LoyaltyGiftCardSales $giftCardSales,
    ) {}

    /**
     * Each invoice line, by id, with what issued credit notes took of it and
     * what is left to credit.
     *
     * @return array<int, array{line: SalesDocumentLine, credited_quantity: string, credited_amount: string, remaining_quantity: string, remaining_amount: string}>
     */
    public function remaining(SalesDocument $invoice): array
    {
        $credited = $this->salesDocumentRepository->creditedLinesOf($invoice)->groupBy('source_line_id');
        $lines    = [];

        foreach ($invoice->lines as $line) {
            $rows     = $credited->get($line->id, collect());
            $quantity = Decimal::sum($rows->pluck('quantity'), 3);
            $amount   = Decimal::sum($rows->pluck('amount'));

            $lines[$line->id] = [
                'line'               => $line,
                'credited_quantity'  => $quantity,
                'credited_amount'    => $amount,
                'remaining_quantity' => $this->floor(bcsub((string) $line->quantity, $quantity, 3), 3),
                'remaining_amount'   => $this->floor(bcsub((string) $line->amount, $amount, 2), 2),
            ];
        }

        return $lines;
    }

    /**
     * The credit note's header discount and totals, and its line rows, for
     * $requested lines: [{source_line_id, quantity, unit_price}] - and, made by
     * izSuite itself, a line's own description and discount amount.
     *
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
     */
    public function build(SalesDocument $invoice, array $requested): array
    {
        $lines = $invoice->lines->keyBy('id');
        $rows  = [];

        foreach (array_values($requested) as $index => $request) {
            $line = $lines->get((int) $request['source_line_id']);

            if (! $line) {
                throw ValidationException::withMessages(["lines.{$index}.source_line_id" => 'This line is not on the invoice.']);
            }

            $rows[] = $this->row($line, $index, (string) $request['quantity'], Decimal::round((string) $request['unit_price']), $request['description'] ?? null, $request['discount'] ?? null);
        }

        $header = [
            'price_tax_mode' => $invoice->price_tax_mode,
            'tax_rounding'   => $invoice->tax_rounding,
            'exchange_rate'  => (string) $invoice->exchange_rate,
            ...$this->documentDiscount($invoice, $rows),
        ];

        [$totals, $rows] = $this->salesDocumentService->totals($header, $rows);

        return [[...array_intersect_key($header, ['discount_type' => true, 'discount_value' => true]), ...$totals], $rows];
    }

    /**
     * Refuses a credit note that would credit more than is left: per line -
     * $rows with their amounts worked out - and in total. $grandTotal is the
     * credit note's.
     */
    public function check(SalesDocument $invoice, array $rows, string $grandTotal): void
    {
        $remaining = $this->remaining($invoice);
        $cards     = $this->giftCardSales->creditable($invoice);
        $errors    = [];

        foreach (array_values($rows) as $index => $row) {
            $left = $remaining[$row['source_line_id']] ?? null;
            $line = $left['line'] ?? null;

            if (! $line) {
                continue;
            }

            if (bccomp((string) $row['quantity'], (string) $line->quantity, 3) > 0) {
                $errors["lines.{$index}.quantity"] = 'More than was invoiced: '.$this->plain((string) $line->quantity).'.';
            } elseif (bccomp((string) $row['unit_price'], (string) $line->unit_price, 2) > 0) {
                $errors["lines.{$index}.unit_price"] = "More than it was invoiced at: {$line->unit_price}.";
            } elseif (bccomp((string) $row['amount'], $left['remaining_amount'], 2) > 0) {
                $errors["lines.{$index}.quantity"] = Decimal::isZero($left['remaining_amount'])
                    ? 'This line has been credited in full already.'
                    : "Only {$invoice->currency} {$left['remaining_amount']} of this line is left to credit.";
            } elseif (isset($cards[$line->id]) && ($problem = $this->giftCardProblem($row, $line, $cards[$line->id]))) {
                $errors["lines.{$index}.{$problem[0]}"] = $problem[1];
            }
        }

        $creditable = $this->salesDocumentRules->creditable($invoice);

        if (! $errors && bccomp($grandTotal, $creditable, 2) > 0) {
            $errors['lines'] = "This credit note comes to {$invoice->currency} {$grandTotal}, but only {$invoice->currency} {$creditable} of the invoice is left to credit.";
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Doc 21 Phase H2g: what is wrong with $row crediting Gift Card $line, of
     * which $creditable cards may be - [field, message] - or null.
     */
    private function giftCardProblem(array $row, SalesDocumentLine $line, int $creditable): ?array
    {
        $quantity = (string) $row['quantity'];

        return match (true) {
            bccomp($quantity, bcadd($quantity, '0', 0), 3) !== 0                   => ['quantity', 'A gift card is credited by whole cards.'],
            bccomp((string) $row['unit_price'], (string) $line->unit_price, 2) !== 0 => ['unit_price', "A gift card is credited at the price it was sold for: {$line->unit_price}."],
            bccomp($quantity, (string) $creditable, 3) > 0                         => ['quantity', $creditable === 0
                ? 'Its gift cards have been used: a used gift card is not credited.'
                : "Only {$creditable} of its gift cards can be credited: the others have been used."],
            default                                                                 => null,
        };
    }

    /**
     * A credit note line made from invoice $line: its quantity and price, the
     * rest as the invoice kept it. Made by izSuite itself (Doc 20 Phase D2b: a
     * subscription's prorated credit), it may say its own $description and
     * give its own $discountAmount - the API's request never carries either.
     */
    private function row(SalesDocumentLine $line, int $index, string $quantity, string $price, ?string $description = null, ?string $discountAmount = null): array
    {
        $discount = $line->discount_type && ! Decimal::isZero((string) $line->discount_value);
        $own      = $discountAmount !== null && ! Decimal::isZero($discountAmount);

        return [
            'source_line_id' => $line->id,
            'position'       => $index + 1,
            'item_id'        => $line->item_id,
            'name'           => $line->name,
            'description'    => $description ?? $line->description,
            'quantity'       => $quantity,
            'unit'           => $line->unit,
            'unit_price'     => $price,
            'discount_type'  => $discountAmount !== null ? ($own ? 'amount' : null) : ($discount ? $line->discount_type : null),
            'discount_value' => match (true) {
                $discountAmount !== null => $own ? Decimal::round($discountAmount) : null,
                ! $discount              => null,
                $line->discount_type === 'amount' => Decimal::round(bcdiv(bcmul((string) $line->discount_value, $quantity, 10), (string) $line->quantity, 10)),
                default                  => (string) $line->discount_value,
            },
            'tax_rate_id'    => $line->tax_rate_id,
            'tax_name'       => $line->tax_name,
            'tax_code'       => $line->tax_code,
            'tax_rate'       => $line->tax_rate !== null ? (string) $line->tax_rate : null,
            'tax_treatment'  => $line->tax_treatment,
            'components'     => null,
            'warranty'       => null,
        ];
    }

    /**
     * The invoice's document discount for these rows: the same percentage, or
     * its amount's share by subtotal - worked out from the rows' own subtotal.
     * A coupon's part of it (Doc 21 Phase G2a) is an amount: with one, the
     * whole discount is shared by subtotal, so none of it is credited back.
     */
    private function documentDiscount(SalesDocument $invoice, array $rows): array
    {
        if (Decimal::isZero((string) $invoice->discount_total)) {
            return ['discount_type' => null, 'discount_value' => null];
        }

        if ($invoice->discount_type === 'percent' && Decimal::isZero((string) $invoice->coupon_discount) && Decimal::isZero((string) $invoice->points_discount)) {
            return ['discount_type' => 'percent', 'discount_value' => (string) $invoice->discount_value];
        }

        [$totals] = $this->salesDocumentService->totals(['price_tax_mode' => $invoice->price_tax_mode, 'tax_rounding' => $invoice->tax_rounding, 'exchange_rate' => '1'], $rows);

        $share = Decimal::isZero((string) $invoice->subtotal) ? '0.00'
            : Decimal::round(bcdiv(bcmul((string) $invoice->discount_total, $totals['subtotal'], 10), (string) $invoice->subtotal, 10));

        return ['discount_type' => 'amount', 'discount_value' => $share];
    }

    /** $value, but never below zero. */
    private function floor(string $value, int $scale): string
    {
        return bccomp($value, '0', $scale) > 0 ? $value : bcadd('0', '0', $scale);
    }

    /** "2.000" as a person writes it: "2". */
    private function plain(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }
}
