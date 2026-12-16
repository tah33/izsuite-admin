<?php

namespace App\Services\Reports\Subscriptions;

use App\Models\User\CustomerSubscriptionChange;
use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use App\Support\Decimal;
use Illuminate\Support\Collection;

/**
 * Plan Changes (Doc 20 section 20.35 - Phase J2b): the plan changes applied
 * in a period, by the plans changed from and to, most first: how many, the
 * upgrades - billing more each period - and downgrades, and the MRR they
 * moved, each period's charges after the change less before, as they come
 * to in a month at today's rate.
 */
class SubscriptionPlanChangesReport extends SubscriptionReport
{
    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $base    = $workspace->base_currency;
        $changes = $this->reports->planChanges($workspace, $filters['from'], $filters['to'], $filters);
        $before  = $this->mrr->of($workspace, $this->side($changes, 'from'));
        $after   = $this->mrr->of($workspace, $this->side($changes, 'to'));
        $rows    = [];
        $unrated = 0;

        foreach ($changes as $change) {
            $key        = "{$change->from_plan_id}:{$change->to_plan_id}";
            $rows[$key] ??= [
                'group' => $this->planName($change->from_name, $change->from_code).' → '.$this->planName($change->to_name, $change->to_code),
                'order' => '', 'changes' => 0, 'upgrades' => 0, 'downgrades' => 0, 'mrr' => '0.00',
            ];
            $rows[$key]['changes']++;
            $rows[$key]['upgrades']   += $change->direction === CustomerSubscriptionChange::UPGRADE ? 1 : 0;
            $rows[$key]['downgrades'] += $change->direction === CustomerSubscriptionChange::DOWNGRADE ? 1 : 0;

            if ($before[(int) $change->id] === null || $after[(int) $change->id] === null) {
                $unrated++;

                continue;
            }

            $rows[$key]['mrr'] = $this->add($rows[$key]['mrr'], $this->subtract($after[(int) $change->id], $before[(int) $change->id]));
        }

        $rows  = $this->sorted($rows, 'change', 'changes');
        $total = Decimal::sum(array_column($rows, 'mrr'));
        $count = array_sum(array_column($rows, 'changes'));
        $up    = array_sum(array_column($rows, 'upgrades'));
        $down  = array_sum(array_column($rows, 'downgrades'));

        return new ReportTable(
            title: $filters['report_name'] ?? 'Plan Changes',
            period: $this->scope($filters),
            columns: [
                $this->column('group', 'From → To'),
                $this->column('changes', 'Changes', 'number'),
                $this->column('upgrades', 'Upgrades', 'number'),
                $this->column('downgrades', 'Downgrades', 'number'),
                $this->column('mrr', 'MRR Change', 'money', $base),
            ],
            rows: $rows,
            totals: $rows === [] ? [] : ['group' => 'Total', 'changes' => $count, 'upgrades' => $up, 'downgrades' => $down, 'mrr' => $total],
            summary: [
                ['label' => 'Plan Changes', 'value' => (string) $count, 'currency' => null, 'type' => 'number'],
                ['label' => 'Upgrades', 'value' => (string) $up, 'currency' => null, 'type' => 'number'],
                ['label' => 'Downgrades', 'value' => (string) $down, 'currency' => null, 'type' => 'number'],
                ['label' => 'Net MRR Change', 'value' => $total, 'currency' => $base],
            ],
            notes: array_values(array_filter([
                "Each change of plan that took effect in the period - narrowed to a plan, a change from or to it; a change of quantities or add-ons, or a plan's new prices taken, is not one. Upgrade: billing more each period; Downgrade: less.",
                "MRR Change: each period's recurring charges after the change less before, after their discount and before tax, as they come to in a month, in the base currency at today's rate.",
                $unrated > 0 ? "{$unrated} in a currency without a rate today ".($unrated === 1 ? 'is' : 'are').' counted without its MRR.' : null,
            ])),
        );
    }

    /** Each change's charges each period on its $side - from or to - billed as that side was: the subscription's way, where it did not change. */
    private function side(Collection $changes, string $side): Collection
    {
        return $changes->map(fn (object $change) => (object) [
            'id'             => $change->id,
            'currency'       => $change->currency,
            'amount'         => $change->{"{$side}_amount"} ?? '0',
            'interval_unit'  => $change->{"{$side}_interval_unit"} ?? $change->interval_unit,
            'interval_count' => $change->{"{$side}_interval_unit"} === null ? $change->interval_count : $change->{"{$side}_interval_count"},
        ]);
    }
}
