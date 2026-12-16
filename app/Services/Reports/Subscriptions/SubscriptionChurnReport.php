<?php

namespace App\Services\Reports\Subscriptions;

use App\Models\User\CustomerSubscription;
use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use Carbon\CarbonImmutable;

/**
 * Churn Rate (Doc 20 section 20.35 - Phase J2b): by month unless by week,
 * every period of the range: the subscriptions active as it began, those
 * made active and those ended in it - cancelled or expired, having been
 * active - and those active as it ended; the churn, those ended as a share
 * of those active as it began, as the Overview counts it; and the MRR they
 * took as a share of the MRR then, at today's charges and rate.
 */
class SubscriptionChurnReport extends SubscriptionReport
{
    /** Its groupings: the first unless asked. */
    public const GROUPS = ['month' => 'Month', 'week' => 'Week'];

    private const ENDED = [CustomerSubscription::CANCELLED, CustomerSubscription::EXPIRED];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by            = array_key_exists($filters['group_by'], self::GROUPS) ? $filters['group_by'] : 'month';
        [$start, $end] = $this->instants($workspace, $filters);
        $base          = $workspace->base_currency;
        $lives         = $this->reports->lifetimes($workspace, $start, $end, $filters);
        $values        = $this->mrr->of($workspace, $lives);
        $days          = $lives->map(fn (object $row) => [
            'id'     => (int) $row->id,
            'from'   => $this->dayOf($workspace, (string) $row->activated_at),
            'to'     => $row->ended_at === null ? null : $this->dayOf($workspace, (string) $row->ended_at),
            'ended'  => in_array($row->status, self::ENDED, true),
        ])->all();
        $rows = $this->periodRows($filters, $by, []);
        $keys = array_keys($rows);

        foreach ($keys as $index => $key) {
            // The period's days in the range.
            $first = max($key, $filters['from']);
            $last  = min(isset($keys[$index + 1]) ? CarbonImmutable::parse($keys[$index + 1])->subDay()->toDateString() : $filters['to'], $filters['to']);
            $rows[$key] += $this->counted($days, $values, $first, $last);
        }

        $rows    = array_values(array_map(fn (array $row) => array_diff_key($row, ['order' => true]), $rows));
        $first   = $rows[0] ?? null;
        $last    = $rows === [] ? null : $rows[count($rows) - 1];
        $ended   = array_sum(array_column($rows, 'ended'));
        $lost    = $this->total(array_column($rows, 'mrr_lost'));
        $churn   = $first === null ? null : $this->share($ended, $first['start']);
        $mrrRate = $first === null ? null : $this->percent($lost, $first['mrr_start']);
        $unrated = count(array_filter($values, fn (?string $value) => $value === null));

        return new ReportTable(
            title: $filters['report_name'] ?? 'Churn Rate',
            period: $this->scope($filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                $this->column('start', 'Active at Start', 'number'),
                $this->column('new', 'New', 'number'),
                $this->column('ended', 'Ended', 'number'),
                $this->column('end', 'Active at End', 'number'),
                $this->column('churn', 'Customer Churn', 'percent'),
                $this->column('mrr_start', 'MRR at Start', 'money', $base),
                $this->column('mrr_lost', 'MRR Lost', 'money', $base),
                $this->column('mrr_churn', 'MRR Churn', 'percent'),
            ],
            rows: $rows,
            totals: $first === null ? [] : [
                'group'     => 'Total', 'start' => $first['start'], 'new' => array_sum(array_column($rows, 'new')), 'ended' => $ended, 'end' => $last['end'],
                'churn'     => $churn, 'mrr_start' => $first['mrr_start'], 'mrr_lost' => $lost, 'mrr_churn' => $mrrRate,
            ],
            summary: array_values(array_filter([
                $churn === null ? null : ['label' => 'Customer Churn', 'value' => $churn, 'currency' => null, 'type' => 'percent'],
                $mrrRate === null ? null : ['label' => 'MRR Churn', 'value' => $mrrRate, 'currency' => null, 'type' => 'percent'],
                ['label' => 'Ended', 'value' => (string) $ended, 'currency' => null, 'type' => 'number'],
                ['label' => 'MRR Lost', 'value' => $lost, 'currency' => $base],
            ])),
            notes: array_values(array_filter([
                "By the business's days. Active at Start: made active before the period's first day and not ended before it; New: made active in it; Ended: cancelled or expired in it, having been active - a trial that ended unconverted is not churn; Active at End: active as its last day ended. Customer Churn: those ended as a share of those active at its start, as the Overview counts it - over the range, all those ended as a share of those active as it began.",
                "MRR at Start and MRR Lost: at the subscriptions' recurring charges now - an ended one's as it ended - so not what MRR was on the day; MRR Churn: the MRR lost as a share of the MRR at the start. ".self::MRR,
                $unrated > 0 ? "{$unrated} in a currency without a rate today ".($unrated === 1 ? 'is' : 'are').' counted without its MRR.' : null,
            ])),
            chart: ['label' => 'group', 'value' => 'ended'],
        );
    }

    /**
     * From $first to $last: those active as it began, made active, ended and active as it ended, the churn, and the MRR then
     * and lost.
     *
     * @param  list<array{id: int, from: string, to: ?string, ended: bool}>  $days
     * @param  array<int, ?string>  $values
     */
    private function counted(array $days, array $values, string $first, string $last): array
    {
        $row = ['start' => 0, 'new' => 0, 'ended' => 0, 'end' => 0, 'mrr_start' => '0.00', 'mrr_lost' => '0.00'];

        foreach ($days as $life) {
            $value = $values[$life['id']] ?? '0';

            if ($life['from'] < $first && ($life['to'] === null || $life['to'] >= $first)) {
                $row['start']++;
                $row['mrr_start'] = $this->add($row['mrr_start'], $value);
            }

            if ($life['from'] >= $first && $life['from'] <= $last) {
                $row['new']++;
            }

            if ($life['ended'] && $life['to'] !== null && $life['to'] >= $first && $life['to'] <= $last) {
                $row['ended']++;
                $row['mrr_lost'] = $this->add($row['mrr_lost'], $value);
            }

            if ($life['from'] <= $last && ($life['to'] === null || $life['to'] > $last)) {
                $row['end']++;
            }
        }

        return [...$row, 'churn' => $this->share($row['ended'], $row['start']), 'mrr_churn' => $this->percent($row['mrr_lost'], $row['mrr_start'])];
    }

    /** @param  list<string>  $amounts */
    private function total(array $amounts): string
    {
        return array_reduce($amounts, fn (string $sum, string $amount) => $this->add($sum, $amount), '0.00');
    }
}
