<?php

namespace App\Services\Reports\Concerns;

use App\Support\Decimal;

/**
 * Rows grouped by period or another way, as POS's reports (Doc 18 Phase H)
 * and eCommerce's (Doc 19 Phase J3) group them: by day, week or month every
 * period of the range shows, a quiet one too, in its order; any other group
 * biggest first, then by name. For a Report: reads its $period.
 */
trait GroupsByPeriod
{
    /** The groupings by period: every one of the range shows, a quiet one too. */
    protected const PERIODS = ['day', 'week', 'month'];

    /** Grouped by period, a row for each of the range - $blank with its label and where it sorts; none otherwise. */
    protected function periodRows(array $filters, string $by, array $blank): array
    {
        if (! in_array($by, self::PERIODS, true)) {
            return [];
        }

        $rows = [];

        foreach ($this->period->buckets($filters['from'], $filters['to'], $by, $filters['week_start'] ?? null) as $key) {
            $rows[$key] = ['group' => $this->period->label($key, $by, $filters['date_format'] ?? null), 'order' => $key, ...$blank];
        }

        return $rows;
    }

    /** Periods and hours in their order; any other group by $by - biggest first - then by name. */
    protected function sorted(array $rows, string $by, string $biggest): array
    {
        uasort($rows, fn (array $a, array $b) => in_array($by, [...self::PERIODS, 'hour'], true)
            ? $a['order'] <=> $b['order']
            : (bccomp((string) $b[$biggest], (string) $a[$biggest], 2) ?: strcmp($a['group'], $b['group'])));

        return array_values(array_map(fn (array $row) => array_diff_key($row, ['order' => true]), $rows));
    }

    /** $total over $count, to the cent - none of no orders. */
    protected function averaged(string $total, int|string $count): ?string
    {
        return bccomp((string) $count, '0', 3) > 0 ? Decimal::round(bcdiv($total, (string) $count, 4)) : null;
    }
}
