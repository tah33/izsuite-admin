<?php

namespace App\Services\Reports\Ecommerce;

use App\Models\User\EcommerceOrderDelivery;
use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use App\Support\Decimal;

/**
 * Digital Product Delivery (Doc 19 section 19.41 - Phase J5b): the digital
 * products and services on the online orders placed in a period - by the
 * business's days, cancelled orders aside - each where it stands now, by
 * product (to start), how each is delivered, or month (every one of the
 * range): how many were ordered, delivered or performed, are still waiting
 * - for payment, or for the business - and were revoked; how often they
 * were downloaded; and in how many days from the order's placing on average.
 */
class EcommerceDigitalDeliveryReport extends EcommerceReport
{
    /** Each grouping's column heading - "digital_method" a key no other report groups by (see RunReportRequest). */
    public const GROUPS = ['product' => 'Product', 'digital_method' => 'Delivered By', 'month' => 'Month'];

    private const METHODS = [
        EcommerceOrderDelivery::DOWNLOAD => 'Download', EcommerceOrderDelivery::EXTERNAL_LINK => 'External link',
        EcommerceOrderDelivery::LICENSE_KEY => 'License key', EcommerceOrderDelivery::MANUAL => 'By hand',
    ];

    private const BLANK = ['ordered' => 0, 'delivered' => 0, 'waiting' => 0, 'revoked' => 0, 'downloads' => 0, 'waited' => 0];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by          = array_key_exists($filters['group_by'] ?? '', self::GROUPS) ? $filters['group_by'] : 'product';
        [$from, $to] = $this->instants($workspace, $filters);
        $rows        = $this->periodRows($filters, $by, self::BLANK);

        foreach ($this->ecommerce->digitalDeliveries($workspace, $from, $to, $filters) as $deliverable) {
            $placed                       = $this->dayOf($workspace, $deliverable->placed_at);
            [$key, $label, $order, $link] = $this->placeOf($filters, $by, $deliverable, $placed);

            $rows[$key] ??= ['group' => $label, 'order' => $order, ...self::BLANK, 'link' => $link];
            $rows[$key]['ordered']++;
            $rows[$key]['downloads'] += (int) $deliverable->downloads;

            // None made yet: waiting - for payment, or for the business.
            match ($deliverable->status ?? EcommerceOrderDelivery::WAITING) {
                EcommerceOrderDelivery::DELIVERED, EcommerceOrderDelivery::PERFORMED => $this->delivered($rows[$key], $placed, (string) ($deliverable->performed_on ?? $this->dayOf($workspace, $deliverable->delivered_at))),
                EcommerceOrderDelivery::REVOKED => $rows[$key]['revoked']++,
                default => $rows[$key]['waiting']++,
            };
        }

        $totals = $this->averages(['group' => 'Total', ...array_map(fn (string $key) => array_sum(array_column($rows, $key)), array_combine(array_keys(self::BLANK), array_keys(self::BLANK)))]);
        $rows   = $this->sorted(array_map(fn (array $row) => $this->averages($row), $rows), $by, 'ordered');

        return new ReportTable(
            title: $filters['report_name'] ?? 'Digital Product Delivery',
            period: $this->scope($filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                $this->column('ordered', 'Ordered', 'number'),
                $this->column('delivered', 'Delivered', 'number'),
                $this->column('waiting', 'Waiting', 'number'),
                $this->column('revoked', 'Revoked', 'number'),
                $this->column('downloads', 'Downloads', 'number'),
                $this->column('days', 'Days to Deliver', 'number'),
            ],
            rows: $rows,
            totals: $totals,
            notes: [
                "The digital products and services on the orders placed in the period, by the business's days, cancelled orders aside - each line of one - where it stands now. Delivered counts those given - a service performed - Waiting those waiting for payment or for the business, Revoked those whose access was taken back.",
                "Downloads counts each time their files were downloaded, whenever it was; Days to Deliver runs from the day the order was placed to the day each was delivered or performed.",
            ],
        );
    }

    /** @return array{0: string, 1: string, 2: string, 3: ?string} where one falls grouped $by - its order placed on day $placed: its key, label, where it sorts and the page it opens */
    private function placeOf(array $filters, string $by, object $deliverable, string $placed): array
    {
        if ($by === 'month') {
            $key = $this->period->bucket($placed, 'month');

            return [$key, $this->period->label($key, 'month', $filters['date_format'] ?? null), $key, null];
        }

        if ($by === 'digital_method') {
            // As its delivery was made - else as its item delivers it now, by hand when it says nothing (EcommerceOrderLine::deliveryMethod()).
            $method = $deliverable->method ?? (isset(self::METHODS[$deliverable->item_method ?? '']) ? $deliverable->item_method : EcommerceOrderDelivery::MANUAL);

            return ($deliverable->kind ?? $deliverable->item_type) === EcommerceOrderDelivery::SERVICE
                ? ['method:service', 'A service, performed', '', null]
                : ["method:{$method}", self::METHODS[$method] ?? 'By hand', '', null];
        }

        return ["product:{$deliverable->item_id}", $deliverable->title, '', "/items/{$deliverable->item_id}"];
    }

    /** One delivered or performed on day $on, of an order placed on day $placed. */
    private function delivered(array &$row, string $placed, string $on): void
    {
        $row['delivered']++;
        $row['waited'] += $this->daysBetween($placed, $on);
    }

    /** A row's - or the totals' - average days to deliver; the days summed to get it, dropped. */
    private function averages(array $row): array
    {
        return [...array_diff_key($row, ['waited' => true]), 'days' => $row['delivered'] > 0 ? Decimal::round(bcdiv((string) $row['waited'], (string) $row['delivered'], 4), 1) : null];
    }
}
