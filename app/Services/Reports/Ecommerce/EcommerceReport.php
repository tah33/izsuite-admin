<?php

namespace App\Services\Reports\Ecommerce;

use App\Models\User\Workspace;
use App\Repositories\User\EcommerceReportRepository;
use App\Repositories\User\ExpenseReportRepository;
use App\Repositories\User\PurchaseReportRepository;
use App\Repositories\User\SalesReportRepository;
use App\Services\Reports\Concerns\GroupsByPeriod;
use App\Services\Reports\Report;
use App\Services\Reports\ReportPeriod;
use App\Services\Reports\SalesFigures;
use App\Services\Shared\BusinessCalendar;
use App\Support\Countries;
use Carbon\CarbonImmutable;

/**
 * One of eCommerce's reports (Doc 19 section 19.41 - Phase J3): its orders'
 * issued invoices - dated as the invoices - and their credit notes - dated as
 * the credit notes - read by EcommerceReportRepository, at the user's
 * locations and narrowed to a location or storefront. An order counts as a
 * sale once, through its invoice (19.43): carts, orders not yet confirmed and
 * those cancelled before it never.
 */
abstract class EcommerceReport extends Report
{
    // Its rows by period, every one of the range, or biggest first; and each one's average order.
    use GroupsByPeriod;

    /** The note every eCommerce report about sales ends with. */
    protected const ONCE = "An online order counts as a sale once its invoice is issued, by the invoice's date - carts, and orders not yet confirmed or cancelled before it, never - each in the base currency at its own rate. Refunds take off what their credit notes credit, by the credit note's date.";

    public function __construct(
        SalesReportRepository $sales,
        SalesFigures $figures,
        ReportPeriod $period,
        PurchaseReportRepository $purchases,
        ExpenseReportRepository $expenses,
        protected EcommerceReportRepository $ecommerce,
        protected BusinessCalendar $calendar,
    ) {
        parent::__construct($sales, $figures, $period, $purchases, $expenses);
    }

    /** $totals with only what $columns show: no figure the page does not show - tax, while taxes do not show. */
    protected function shown(array $totals, array $columns): array
    {
        return array_intersect_key($totals, array_flip(array_column($columns, 'key')));
    }

    /** The period a report covers, and the storefront it is narrowed to. */
    protected function scope(array $filters): string
    {
        return $this->between($filters).(isset($filters['storefront']) ? " · {$filters['storefront']->name}" : '');
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: ?string} where a sale or refund falls grouped $by: its key, label,
     *                                                         where it sorts - a period by its document's date - and the page it opens
     */
    protected function groupOf(array $filters, string $by, object $record): array
    {
        if (in_array($by, self::PERIODS, true)) {
            $key = $this->period->bucket((string) $record->document_date, $by, $filters['week_start'] ?? null);

            return [$key, $this->period->label($key, $by, $filters['date_format'] ?? null), $key, null];
        }

        return match ($by) {
            'storefront' => ['storefront:'.($record->storefront_id ?? 0), $record->storefront_name ?? 'Removed', '', null],
            'location'   => ['location:'.($record->location_id ?? 0), $record->location_name ?? 'No location', '', null],
            'customer'   => ['customer:'.($record->contact_id ?? 0), $record->contact_name ?? 'Removed', '', $record->contact_name ? "/contacts/{$record->contact_id}" : null],
            'country'    => $this->countryOf($record),
            'source'     => $this->named('source', $this->sourceOf($record), 'Direct or not known'),
            'campaign'   => $this->named('campaign', $this->campaign($record)['campaign'] ?? null, 'No campaign'),
        };
    }

    /** An order's country: where it was sent - else its billing address's, for one collected or with nothing to send. */
    private function countryOf(object $record): array
    {
        $code = $this->decoded($record->shipping_address)['country'] ?? $this->decoded($record->billing_address)['country'] ?? null;

        return ['country:'.($code ?? ''), Countries::name($code) ?? 'Not known', '', null];
    }

    /** Where an order's visit came from: its utm source - else the site that sent it, without its "www." - or none. */
    private function sourceOf(object $record): ?string
    {
        $campaign = $this->campaign($record);
        $host     = parse_url((string) ($campaign['referrer'] ?? ''), PHP_URL_HOST);

        return ($campaign['source'] ?? null) ?: ($host ? preg_replace('/^www\./i', '', $host) : null);
    }

    /** A group named as its orders gave it - "facebook" and "Facebook" one - or $none. */
    protected function named(string $kind, ?string $name, string $none): array
    {
        $name = trim((string) $name);

        return $name === '' ? ["{$kind}:", $none, '', null] : ["{$kind}:".mb_strtolower($name), $name, '', null];
    }

    /** @return array{source?: string, medium?: string, campaign?: string, referrer?: string} */
    private function campaign(object $record): array
    {
        return $this->decoded($record->campaign);
    }

    /** A JSON column as read by the query builder - text - or as cast already. */
    protected function decoded(mixed $value): array
    {
        return is_array($value) ? $value : (is_string($value) ? (json_decode($value, true) ?: []) : []);
    }

    /** The business's day $moment - read in UTC - fell on: "2026-11-29" (Phase J4b). */
    protected function dayOf(Workspace $workspace, mixed $moment): string
    {
        return CarbonImmutable::parse((string) $moment, 'UTC')->setTimezone($this->calendar->timezone($workspace))->toDateString();
    }

    /** Whole days from day $from to day $to - each "2026-11-29", or a moment on it - none before it. */
    protected function daysBetween(string $from, string $to): int
    {
        return max(0, intdiv(strtotime(substr($to, 0, 10).' UTC') - strtotime(substr($from, 0, 10).' UTC'), 86400));
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} the first and last moments of the period's business days, in UTC */
    protected function instants(Workspace $workspace, array $filters): array
    {
        $zone = $this->calendar->timezone($workspace);

        return [CarbonImmutable::parse($filters['from'], $zone)->startOfDay()->utc(), CarbonImmutable::parse($filters['to'], $zone)->endOfDay()->utc()];
    }

    /**
     * The period's product lines invoiced less those credited, grouped $by
     * product, category or brand - a product by the name it sold under - with
     * their quantities, and sales before tax after each line's share of its
     * document's discount, in the base currency. Delivery is no product's.
     */
    protected function lineRows(Workspace $workspace, array $filters, string $by): array
    {
        $rows  = [];
        $sides = [
            'sold'     => $this->ecommerce->saleLines($workspace, $filters['from'], $filters['to'], $filters),
            'refunded' => $this->ecommerce->refundLines($workspace, $filters['from'], $filters['to'], $filters),
        ];

        foreach ($sides as $side => $lines) {
            foreach ($lines as $line) {
                [$key, $label] = match ($by) {
                    'product'  => ["product:{$line->item_id}", $line->name],
                    'category' => ['category:'.($line->category_id ?? 0), $line->category_name ?? 'No category'],
                    'brand'    => ['brand:'.($line->brand_id ?? 0), $line->brand_name ?? 'No brand'],
                };
                $rows[$key] ??= [
                    'group' => $label, 'quantity' => '0.000', 'net_sales' => '0.00', 'refunded_quantity' => '0.000', 'refunds' => '0.00', 'link' => $by === 'product' ? "/items/{$line->item_id}" : null,
                    // Phase J5b: a product's purchase price now, for the estimated margin - no column of its own.
                    'unit_cost' => $line->purchase_price,
                ];
                $net = $this->figures->lineNet($line);

                if ($side === 'sold') {
                    $rows[$key]['quantity']  = bcadd($rows[$key]['quantity'], (string) $line->quantity, 3);
                    $rows[$key]['net_sales'] = $this->add($rows[$key]['net_sales'], $net);
                } else {
                    $rows[$key]['refunded_quantity'] = bcadd($rows[$key]['refunded_quantity'], (string) $line->quantity, 3);
                    $rows[$key]['refunds']           = $this->add($rows[$key]['refunds'], $net);
                }
            }
        }

        return array_map(fn (array $row) => [...$row, 'net' => $this->subtract($row['net_sales'], $row['refunds'])], $rows);
    }
}
