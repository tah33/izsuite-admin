<?php

namespace App\Services\Reports\Marketing;

use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use App\Support\Decimal;

/**
 * Campaign Conversion (Doc 21 section 21.35 - Phase J1): how the campaign
 * e-mails that went in a period turned into purchases since - how many
 * brought a visit to the store, how many led to an order or a sale, the
 * orders, sales and new customers they made, and what those sales came to
 * for whoever may see Sales' values - by campaign or journey, or by the day,
 * week or month the e-mails went.
 */
class CampaignConversionReport extends MarketingReport
{
    /** Each grouping's column heading. */
    public const GROUPS = ['campaign' => 'Campaign', 'day' => 'Day', 'week' => 'Week', 'month' => 'Month'];

    private const NOTHING = ['conversions' => 0, 'orders' => 0, 'invoices' => 0, 'new_customers' => 0, 'sales' => '0.00'];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by      = array_key_exists($filters['group_by'] ?? '', self::GROUPS) ? $filters['group_by'] : 'campaign';
        $base    = $workspace->base_currency;
        $sees    = $this->seesSales();
        $led     = $this->led($workspace, $filters, $by);
        $counted = array_filter($this->counted($workspace, $filters, $by), fn (array $row) => $row['sent'] > 0 || $by !== 'campaign');
        $rows    = [];

        foreach ($counted as $key => $row) {
            $rows[] = [...$row, ...($led['rows'][$key] ?? self::NOTHING)];
        }

        $rows   = $this->sorted($rows, $by, 'conversions');
        $totals = $this->figures([...$this->counts($rows, ['sent', 'visit']), ...$led['total']], $sees);

        return new ReportTable(
            title: $filters['report_name'] ?? 'Campaign Conversion',
            period: $this->scope($filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                $this->column('sent', 'E-mails', 'number'),
                $this->column('visited', 'Visited the Store', 'number'),
                $this->column('conversions', 'Conversions', 'number'),
                $this->column('rate', 'Conversion Rate', 'percent'),
                $this->column('orders', 'Orders', 'number'),
                $this->column('invoices', 'Sales', 'number'),
                $this->column('new_customers', 'New Customers', 'number'),
                ...($sees ? [$this->column('sales', 'Attributed Sales', 'money', $base), $this->column('per_email', 'Per E-mail', 'money', $base)] : []),
            ],
            rows: array_map(fn (array $row) => ['group' => $row['group'], ...$this->figures($row, $sees), 'link' => $row['link'] ?? null], $rows),
            totals: ['group' => 'Total', ...$totals],
            summary: [
                ['label' => 'Conversions', 'value' => (string) $totals['conversions'], 'currency' => null, 'type' => 'number'],
                ['label' => 'Conversion Rate', 'value' => $totals['rate'] ?? '0.0', 'currency' => null, 'type' => 'percent'],
                ['label' => 'New Customers', 'value' => (string) $totals['new_customers'], 'currency' => null, 'type' => 'number'],
                ...($sees ? [['label' => 'Attributed Sales', 'value' => $totals['sales'], 'currency' => $base]] : []),
            ],
            notes: [
                'The e-mails that went in the period, and what they have led to since. A conversion is an e-mail that led to an order or a sale; the Conversion Rate is their share of the e-mails.',
                $this->attributed($workspace),
                "Orders are your store's; Sales are the invoices issued, for those orders or in Sales and at the till. New Customers are those whose first sale it was.",
            ],
            chart: in_array($by, self::PERIODS, true) ? ['label' => 'group', 'value' => 'conversions'] : null,
        );
    }

    /** A row's - or the totals' - figures, their amounts for whoever may see them. */
    private function figures(array $row, bool $sees): array
    {
        return [
            'sent'          => $row['sent'],
            'visited'       => $row['visit'],
            'conversions'   => $row['conversions'],
            'rate'          => $this->share($row['conversions'], $row['sent']),
            'orders'        => $row['orders'],
            'invoices'      => $row['invoices'],
            'new_customers' => $row['new_customers'],
            ...($sees ? ['sales' => $row['sales'], 'per_email' => $row['sent'] > 0 ? Decimal::round(bcdiv($row['sales'], (string) $row['sent'], 4)) : null] : []),
        ];
    }
}
