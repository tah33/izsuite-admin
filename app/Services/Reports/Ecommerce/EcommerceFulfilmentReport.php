<?php

namespace App\Services\Reports\Ecommerce;

use App\Models\User\EcommerceFulfilment;
use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use App\Support\Decimal;

/**
 * Fulfilment Performance (Doc 19 section 19.41 - Phase J4b): the shipments
 * and pickups sent or made ready in a period, cancelled ones aside - by
 * month (every one of the range), week, day, the location each went from,
 * carrier or delivery method. How many, how many days after its order was
 * placed each went, how many arrived or were collected and in how many days,
 * how many arrived within the latest day their shipping method promised at
 * checkout and how many after it, and how many are still out.
 */
class EcommerceFulfilmentReport extends EcommerceReport
{
    /** Each grouping's column heading - its own keys: no other report groups by them (see RunReportRequest). */
    public const GROUPS = [
        'month' => 'Month', 'week' => 'Week', 'day' => 'Day', 'sent_from' => 'Sent From', 'carrier' => 'Carrier', 'delivery_method' => 'Delivery Method',
    ];

    private const BLANK = ['sent' => 0, 'waited' => 0, 'delivered' => 0, 'travelled' => 0, 'on_time' => 0, 'late' => 0, 'out' => 0];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by   = array_key_exists($filters['group_by'] ?? '', self::GROUPS) ? $filters['group_by'] : 'month';
        $rows = $this->periodRows($filters, $by, self::BLANK);

        foreach ($this->ecommerce->fulfilments($workspace, $filters['from'], $filters['to'], $filters) as $parcel) {
            [$key, $label, $order] = $this->placeOf($filters, $by, $parcel);
            $rows[$key] ??= ['group' => $label, 'order' => $order, ...self::BLANK];
            $rows[$key]['sent']++;
            $rows[$key]['waited'] += $this->daysBetween($this->dayOf($workspace, $parcel->placed_at), (string) $parcel->fulfilled_on);

            if (! $parcel->completed_on) {
                $rows[$key]['out']++;

                continue;
            }

            $days                     = $this->daysBetween((string) $parcel->fulfilled_on, (string) $parcel->completed_on);
            $promised                 = $parcel->kind === EcommerceFulfilment::SHIPMENT ? ($this->decoded($parcel->delivery_snapshot)['days_max'] ?? null) : null;
            $rows[$key]['delivered']++;
            $rows[$key]['travelled'] += $days;

            if ($promised !== null) {
                $rows[$key][$days <= (int) $promised ? 'on_time' : 'late']++;
            }
        }

        // Totalled before the rows' days are averaged.
        $totals = $this->averages(['group' => 'Total', ...array_map(fn (string $key) => array_sum(array_column($rows, $key)), array_combine(array_keys(self::BLANK), array_keys(self::BLANK)))]);
        $rows   = $this->sorted(array_map(fn (array $row) => $this->averages($row), $rows), $by, 'sent');

        return new ReportTable(
            title: $filters['report_name'] ?? 'Fulfilment Performance',
            period: $this->scope($filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                $this->column('sent', 'Sent', 'number'),
                $this->column('days_to_send', 'Days to Send', 'number'),
                $this->column('delivered', 'Delivered', 'number'),
                $this->column('days_to_deliver', 'Days to Deliver', 'number'),
                $this->column('on_time', 'On Time', 'number'),
                $this->column('late', 'Late', 'number'),
                $this->column('on_time_rate', 'On-Time Rate', 'percent'),
                $this->column('out', 'Still Out', 'number'),
            ],
            rows: $rows,
            totals: $totals,
            notes: [
                "The shipments and pickups sent or made ready in the period, by the business's days, cancelled ones aside. Days to Send runs from the day its order was placed; Days to Deliver from the day it went to the day it arrived or was collected.",
                'On Time counts the shipments that arrived within the latest day their shipping method promised at checkout, Late those after it - a pickup, or a method that promised none, neither. Still Out counts those not yet delivered or collected.',
            ],
        );
    }

    /** @return array{0: string, 1: string, 2: string} where a shipment or pickup falls grouped $by: its key, label, and where it sorts */
    private function placeOf(array $filters, string $by, object $parcel): array
    {
        if (in_array($by, self::PERIODS, true)) {
            $key = $this->period->bucket((string) $parcel->fulfilled_on, $by, $filters['week_start'] ?? null);

            return [$key, $this->period->label($key, $by, $filters['date_format'] ?? null), $key];
        }

        $name = trim((string) ($this->decoded($parcel->delivery_snapshot)['name'] ?? ''));

        return match ($by) {
            'sent_from'       => ['location:'.($parcel->location_id ?? 0), $parcel->location_name ?? 'Not known', ''],
            'carrier'         => $parcel->kind === EcommerceFulfilment::PICKUP ? ['carrier:pickup', 'Collected', ''] : array_slice($this->named('carrier', $parcel->carrier, 'No carrier'), 0, 3),
            'delivery_method' => ['method:'.mb_strtolower("{$parcel->delivery}:{$name}"), $parcel->kind === EcommerceFulfilment::PICKUP ? 'Pickup - '.($name ?: 'Not known') : ($name ?: 'Not known'), ''],
        };
    }

    /** A row's - or the totals' - average days to send and deliver, and on-time rate; the days summed to get them, dropped. */
    private function averages(array $row): array
    {
        $days = fn (int $sum, int $count) => $count > 0 ? Decimal::round(bcdiv((string) $sum, (string) $count, 4), 1) : null;

        return [
            ...array_diff_key($row, ['waited' => true, 'travelled' => true]),
            'days_to_send'    => $days($row['waited'], $row['sent']),
            'days_to_deliver' => $days($row['travelled'], $row['delivered']),
            'on_time_rate'    => $this->share($row['on_time'], $row['on_time'] + $row['late']),
        ];
    }
}
