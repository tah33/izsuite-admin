<?php

namespace App\Services\Reports\Subscriptions;

use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use App\Support\Decimal;

/**
 * Cancellation Reasons (Doc 20 section 20.35 - Phase J2a): the subscriptions
 * cancelled in a period, having been active, by their reason as written -
 * one reason however its letters and spaces were typed, a reason being free
 * text - most given first: how many, their share, how many the customer and
 * the business asked for, and the MRR lost.
 */
class SubscriptionCancellationReasonsReport extends SubscriptionReport
{
    public function build(Workspace $workspace, array $filters): ReportTable
    {
        [$start, $end] = $this->instants($workspace, $filters);
        $cancelled     = $this->reports->cancelled($workspace, $start, $end, $filters);
        $values        = $this->mrr->of($workspace, $cancelled);
        $base          = $workspace->base_currency;
        $rows          = [];

        foreach ($cancelled as $subscription) {
            $reason     = $this->overdue($subscription) ? 'Overdue invoices' : $this->cancelReason($subscription);
            $key        = mb_strtolower($reason);
            $rows[$key] ??= ['group' => $reason === '' ? 'No reason given' : $reason, 'order' => '', 'subscriptions' => 0, 'customer' => 0, 'business' => 0, 'mrr' => '0.00'];
            $rows[$key]['subscriptions']++;
            $rows[$key]['mrr'] = $this->add($rows[$key]['mrr'], $values[(int) $subscription->id] ?? '0');

            if (in_array($subscription->cancel_requested_by, ['customer', 'business'], true)) {
                $rows[$key][$subscription->cancel_requested_by]++;
            }
        }

        $count   = array_sum(array_column($rows, 'subscriptions'));
        $rows    = $this->sorted(array_map(fn (array $row) => [...$row, 'share' => $this->share($row['subscriptions'], $count)], $rows), 'reason', 'subscriptions');
        $total   = Decimal::sum(array_column($rows, 'mrr'));
        $unrated = count(array_filter($values, fn (?string $value) => $value === null));

        return new ReportTable(
            title: $filters['report_name'] ?? 'Cancellation Reasons',
            period: $this->scope($filters),
            columns: [
                $this->column('group', 'Reason'),
                $this->column('subscriptions', 'Subscriptions', 'number'),
                $this->column('share', 'Share', 'percent'),
                $this->column('customer', 'By the Customer', 'number'),
                $this->column('business', 'By the Business', 'number'),
                $this->column('mrr', 'MRR Lost', 'money', $base),
            ],
            rows: $rows,
            totals: $rows === [] ? [] : [
                'group'    => 'Total', 'subscriptions' => $count, 'share' => '100.0',
                'customer' => array_sum(array_column($rows, 'customer')), 'business' => array_sum(array_column($rows, 'business')), 'mrr' => $total,
            ],
            summary: [
                ['label' => 'Cancellations', 'value' => (string) $count, 'currency' => null, 'type' => 'number'],
                ['label' => 'MRR Lost', 'value' => $total, 'currency' => $base],
            ],
            notes: array_values(array_filter([
                "Each subscription cancelled in the period, having been active, by the business's days, under its reason as written - letter case and spaces aside, a reason being free text - and those the business's rules cancelled for overdue invoices under Overdue invoices. By the Customer: asked for by them, in the portal or through the business; By the Business: asked for by it, or by its rules for overdue invoices.",
                'MRR Lost: their recurring charges as they ended. '.self::MRR,
                $unrated > 0 ? "{$unrated} in a currency without a rate today ".($unrated === 1 ? 'is' : 'are').' counted without its MRR.' : null,
            ])),
        );
    }
}
