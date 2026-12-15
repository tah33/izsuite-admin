<?php

namespace App\Services\Reports\Subscriptions;

use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use App\Support\Decimal;

/**
 * MRR Summary (Doc 20 section 20.35 - Phase J1): the subscriptions billed
 * now - active, Past Due among them, or to be cancelled, and paused ones
 * whose billing goes on - and their MRR and ARR as Phase I1 reckons them, by
 * plan unless grouped by customer, location, currency or billing interval,
 * biggest first. As they stand today: no period. One in a currency without a
 * rate today is left out, and counted in a note.
 */
class SubscriptionMrrReport extends SubscriptionReport
{
    /** Its groupings: the first unless asked. */
    public const GROUPS = ['plan' => 'Plan', 'customer' => 'Customer', 'location' => 'Location', 'currency' => 'Currency', 'interval' => 'Billing Interval'];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by        = array_key_exists($filters['group_by'], self::GROUPS) ? $filters['group_by'] : 'plan';
        $billing   = $this->reports->billing($workspace, $filters);
        $values    = $this->mrr->of($workspace, $billing);
        $base      = $workspace->base_currency;
        $rows      = [];
        $customers = [];

        foreach ($billing as $subscription) {
            if (($value = $values[(int) $subscription->id]) === null) {
                continue;
            }

            [$key, $label, $link] = $this->subscriptionGroup($by, $subscription);
            $rows[$key] ??= ['group' => $label, 'order' => '', 'subscriptions' => 0, 'mrr' => '0.00', 'link' => $link];
            $rows[$key]['subscriptions']++;
            $rows[$key]['mrr']               = $this->add($rows[$key]['mrr'], $value);
            $customers[$subscription->contact_id] = true;
        }

        $total = Decimal::sum(array_column($rows, 'mrr'));
        $count = array_sum(array_column($rows, 'subscriptions'));
        $rows  = $this->sorted(array_map(fn (array $row) => [
            ...$row,
            'arr'     => Decimal::round(bcmul($row['mrr'], '12', 2)),
            'share'   => $this->percent($row['mrr'], $total),
            'average' => $this->averaged($row['mrr'], $row['subscriptions']),
        ], $rows), $by, 'mrr');
        $arr     = Decimal::round(bcmul($total, '12', 2));
        $unrated = count(array_filter($values, fn (?string $value) => $value === null));

        return new ReportTable(
            title: $filters['report_name'] ?? 'MRR Summary',
            period: 'As they stand on '.$this->day($this->calendar->today($workspace)->toDateString(), $filters).$this->onPlan($filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                $this->column('subscriptions', 'Subscriptions', 'number'),
                $this->column('mrr', 'MRR', 'money', $base),
                $this->column('arr', 'ARR', 'money', $base),
                $this->column('share', 'Share of MRR', 'percent'),
                $this->column('average', 'Average MRR', 'money', $base),
            ],
            rows: $rows,
            totals: $rows === [] ? [] : ['group' => 'Total', 'subscriptions' => $count, 'mrr' => $total, 'arr' => $arr, 'share' => '100.0', 'average' => $this->averaged($total, $count)],
            summary: [
                ['label' => 'MRR', 'value' => $total, 'currency' => $base],
                ['label' => 'ARR', 'value' => $arr, 'currency' => $base],
                ['label' => 'Average per Customer', 'value' => $this->averaged($total, count($customers)) ?? '0.00', 'currency' => $base],
            ],
            notes: array_values(array_filter([
                'The subscriptions billed now: active, Past Due among them, or to be cancelled, and paused ones whose billing goes on.',
                self::MRR,
                $unrated > 0 ? "{$unrated} in a currency without a rate today ".($unrated === 1 ? 'is' : 'are').' not counted.' : null,
            ])),
        );
    }
}
