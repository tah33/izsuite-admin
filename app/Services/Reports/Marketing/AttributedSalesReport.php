<?php

namespace App\Services\Reports\Marketing;

use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use App\Support\Decimal;
use Illuminate\Support\Collection;

/**
 * Attributed Sales (Doc 21 section 21.35 - Phase J1): the orders and sales
 * of a period that campaign e-mails brought, by the campaign or journey each
 * is put down to, or by the purchase's own day, week, month or location -
 * and what they came to: by an e-mail's link, or within the attribution
 * period after one. Every sale is one the sales reports count already.
 */
class AttributedSalesReport extends MarketingReport
{
    /** Each grouping's column heading. */
    public const GROUPS = ['campaign' => 'Campaign', 'day' => 'Day', 'week' => 'Week', 'month' => 'Month', 'location' => 'Location'];

    private const BLANK = ['orders' => 0, 'invoices' => 0, 'by_link' => '0.00', 'by_period' => '0.00', 'sales' => '0.00', 'average' => null];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by          = array_key_exists($filters['group_by'] ?? '', self::GROUPS) ? $filters['group_by'] : 'campaign';
        $base        = $workspace->base_currency;
        [$from, $to] = $this->instants($workspace, $filters);
        $purchases   = $this->brought->between($workspace, $from, $to, $this->saleLocations($filters), $this->source($filters));
        $rows        = $this->sorted($this->grouped($workspace, $filters, $by, $purchases), $by, 'sales');
        $totals      = $this->figures($purchases);

        return new ReportTable(
            title: $filters['report_name'] ?? 'Attributed Sales',
            period: $this->scope($filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                $this->column('orders', 'Orders', 'number'),
                $this->column('invoices', 'Sales', 'number'),
                $this->column('by_link', 'By Link', 'money', $base),
                $this->column('by_period', 'After an E-mail', 'money', $base),
                $this->column('sales', 'Attributed Sales', 'money', $base),
                $this->column('average', 'Average Sale', 'money', $base),
            ],
            rows: $rows,
            totals: ['group' => 'Total', ...$totals],
            summary: [
                ['label' => 'Attributed Sales', 'value' => $totals['sales'], 'currency' => $base],
                ['label' => 'Sales', 'value' => (string) $totals['invoices'], 'currency' => null, 'type' => 'number'],
                ['label' => 'Average Sale', 'value' => $totals['average'] ?? '0.00', 'currency' => $base],
            ],
            notes: [
                "The period's own orders and sales, whenever the e-mail went. {$this->attributed($workspace)}",
                "By Link are the orders an e-mail's link brought; After an E-mail, the other purchases of people one had gone to. An order counts once placed, its value once invoiced.",
            ],
            chart: in_array($by, self::PERIODS, true) ? ['label' => 'group', 'value' => 'sales'] : null,
        );
    }

    /** $purchases' figures grouped $by: every period of the range, or each campaign or location with a purchase. */
    private function grouped(Workspace $workspace, array $filters, string $by, Collection $purchases): array
    {
        $campaigns = $by === 'campaign' ? $this->marketing->campaigns($purchases->pluck('campaign_id')->unique()->values()->all()) : collect();
        $locations = $by === 'location' ? $this->locations->namesFor($workspace, $purchases->pluck('location_id')->filter()->unique()->values()->all()) : [];
        $rows      = $this->periodRows($filters, $by, self::BLANK);
        $groupOf   = fn (array $purchase): array => match ($by) {
            'campaign' => $this->sourceOf($campaigns->get($purchase['campaign_id']), $filters),
            'location' => ['location:'.$purchase['location_id'], $locations[$purchase['location_id']] ?? 'No Location', null],
            default    => [$this->period->bucket($this->dayOf($workspace, $purchase['at']), $by, $filters['week_start'] ?? null), '', null],
        };

        foreach ($purchases->groupBy(fn (array $purchase) => $groupOf($purchase)[0]) as $key => $group) {
            [, $name, $link] = $groupOf($group->first());
            $rows[$key]      = [...($rows[$key] ?? ['group' => $name, 'link' => $link]), ...$this->figures($group)];
        }

        return $rows;
    }

    /** What $purchases came to. */
    private function figures(Collection $purchases): array
    {
        $invoiced = $purchases->whereNotNull('invoice');
        $sum      = fn (Collection $purchases) => Decimal::sum($purchases->pluck('invoice.base'));
        $sales    = $sum($invoiced);

        return [
            'orders'    => $purchases->where('kind', 'order')->count(),
            'invoices'  => $invoiced->count(),
            'by_link'   => $sum($invoiced->where('method', 'link')),
            'by_period' => $sum($invoiced->where('method', 'period')),
            'sales'     => $sales,
            'average'   => $this->averaged($sales, $invoiced->count()),
        ];
    }
}
