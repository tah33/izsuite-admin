<?php

namespace App\Services\Reports\Subscriptions;

use App\Models\User\CustomerSubscription;
use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use App\Support\Decimal;

/**
 * Subscriptions by Status (Doc 20 section 20.35 - Phase J2a): every one of
 * the business's subscriptions as it stands today, a row per standing as the
 * Subscriptions page names it - Past Due an active one's while an invoice of
 * it is overdue, Suspended a paused one's held for its overdue invoices -
 * each opening that page at it: how many, their share, and the MRR of those
 * billed now, as MRR Summary counts it.
 */
class SubscriptionStatusReport extends SubscriptionReport
{
    /** The standings, in the Subscriptions page's order. */
    private const STANDINGS = [
        CustomerSubscription::DRAFT                  => 'Draft',
        CustomerSubscription::TRIALING               => 'Trialing',
        CustomerSubscription::ACTIVE                 => 'Active',
        CustomerSubscription::PAST_DUE               => 'Past Due',
        CustomerSubscription::PAUSED                 => 'Paused',
        CustomerSubscription::SUSPENDED              => 'Suspended',
        CustomerSubscription::CANCELLATION_SCHEDULED => 'Cancellation Scheduled',
        CustomerSubscription::EXPIRED                => 'Expired',
        CustomerSubscription::CANCELLED              => 'Cancelled',
    ];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $base    = $workspace->base_currency;
        $billing = $this->reports->billing($workspace, $filters);
        $values  = $this->mrr->of($workspace, $billing);
        $counted = array_map(fn (string $label) => ['group' => $label, 'subscriptions' => 0, 'mrr' => '0.00'], self::STANDINGS);

        foreach ($this->reports->standing($workspace, $filters) as $subscription) {
            $standing = $this->standing($subscription->status, $subscription->dunning);
            $counted[$standing] ??= ['group' => ucfirst(str_replace('_', ' ', $standing)), 'subscriptions' => 0, 'mrr' => '0.00'];
            $counted[$standing]['subscriptions']++;
            $counted[$standing]['mrr'] = $this->add($counted[$standing]['mrr'], $values[(int) $subscription->id] ?? '0');
        }

        $count = array_sum(array_column($counted, 'subscriptions'));
        $rows  = [];

        foreach ($counted as $standing => $row) {
            if ($row['subscriptions'] > 0) {
                $rows[] = [...$row, 'share' => $this->share($row['subscriptions'], $count), 'link' => "/subscriptions?status={$standing}"];
            }
        }

        $total   = Decimal::sum(array_column($rows, 'mrr'));
        $unrated = count(array_filter($values, fn (?string $value) => $value === null));

        return new ReportTable(
            title: $filters['report_name'] ?? 'Subscriptions by Status',
            period: 'As they stand on '.$this->day($this->calendar->today($workspace)->toDateString(), $filters).$this->onPlan($filters),
            columns: [
                $this->column('group', 'Status'),
                $this->column('subscriptions', 'Subscriptions', 'number'),
                $this->column('share', 'Share', 'percent'),
                $this->column('mrr', 'MRR', 'money', $base),
            ],
            rows: $rows,
            totals: $rows === [] ? [] : ['group' => 'Total', 'subscriptions' => $count, 'share' => '100.0', 'mrr' => $total],
            summary: [
                ['label' => 'Subscriptions', 'value' => (string) $count, 'currency' => null, 'type' => 'number'],
                ['label' => 'Billed Now', 'value' => (string) $billing->count(), 'currency' => null, 'type' => 'number'],
                ['label' => 'MRR', 'value' => $total, 'currency' => $base],
            ],
            notes: array_values(array_filter([
                'Each subscription as it stands today: Past Due is an active one with an invoice overdue, Suspended a paused one held for its overdue invoices. MRR is of those billed now - active, Past Due among them, or to be cancelled, and paused ones whose billing goes on.',
                self::MRR,
                $unrated > 0 ? "{$unrated} in a currency without a rate today ".($unrated === 1 ? 'is' : 'are').' counted without its MRR.' : null,
            ])),
        );
    }

    /** Its standing as the Subscriptions page shows it: Past Due in place of Active, Suspended in place of Paused. */
    private function standing(string $status, ?string $dunning): string
    {
        return match (true) {
            $status === CustomerSubscription::ACTIVE && $dunning === CustomerSubscription::PAST_DUE  => CustomerSubscription::PAST_DUE,
            $status === CustomerSubscription::PAUSED && $dunning === CustomerSubscription::SUSPENDED => CustomerSubscription::SUSPENDED,
            default                                                                                  => $status,
        };
    }
}
