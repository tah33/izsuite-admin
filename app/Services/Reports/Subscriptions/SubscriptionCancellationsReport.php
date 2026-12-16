<?php

namespace App\Services\Reports\Subscriptions;

use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use App\Support\Decimal;
use Carbon\CarbonImmutable;

/**
 * Cancelled Subscriptions (Doc 20 section 20.35 - Phase J2a): each
 * subscription cancelled in a period, having been active, in the order they
 * ended - each opening its page: when its cancellation was asked for and by
 * whom, why, how long it had been active, the credit note of its unused
 * days, and the MRR it took.
 */
class SubscriptionCancellationsReport extends SubscriptionReport
{
    public function build(Workspace $workspace, array $filters): ReportTable
    {
        [$start, $end] = $this->instants($workspace, $filters);
        $cancelled     = $this->reports->cancelled($workspace, $start, $end, $filters);
        $values        = $this->mrr->of($workspace, $cancelled);
        $base          = $workspace->base_currency;
        $rows          = [];

        foreach ($cancelled as $subscription) {
            $ended  = $this->dayOf($workspace, (string) $subscription->ended_at);
            $rows[] = [
                'number'   => $subscription->number,
                'customer' => $subscription->contact_name ?? 'Removed',
                'plan'     => $this->planName($subscription->plan_name, $subscription->plan_code),
                'asked_on' => $this->dayOf($workspace, (string) ($subscription->cancel_scheduled_at ?? $subscription->ended_at)),
                'ended_on' => $ended,
                'asked_by' => $this->askedBy($subscription),
                'reason'   => $this->cancelReason($subscription),
                'days'     => (int) CarbonImmutable::parse($this->dayOf($workspace, (string) $subscription->activated_at))->diffInDays(CarbonImmutable::parse($ended)),
                'credit'   => $subscription->credit_number,
                'mrr'      => $values[(int) $subscription->id],
                'link'     => "/subscriptions/{$subscription->id}",
            ];
        }

        $total     = Decimal::sum(array_map(fn (array $row) => $row['mrr'] ?? '0', $rows));
        $customers = count(array_filter($cancelled->all(), fn (object $row) => $row->cancel_requested_by === 'customer'));
        $unrated   = count(array_filter($values, fn (?string $value) => $value === null));

        return new ReportTable(
            title: $filters['report_name'] ?? 'Cancelled Subscriptions',
            period: $this->scope($filters),
            columns: [
                $this->column('number', 'Subscription'),
                $this->column('customer', 'Customer'),
                $this->column('plan', 'Plan'),
                $this->column('asked_on', 'Asked On', 'date'),
                $this->column('ended_on', 'Cancelled On', 'date'),
                $this->column('asked_by', 'Asked By'),
                $this->column('reason', 'Reason'),
                $this->column('days', 'Days Active', 'number'),
                $this->column('credit', 'Credit Note'),
                $this->column('mrr', 'MRR Lost', 'money', $base),
            ],
            rows: $rows,
            totals: $rows === [] ? [] : ['number' => 'Total', 'mrr' => $total],
            summary: [
                ['label' => 'Cancelled', 'value' => (string) count($rows), 'currency' => null, 'type' => 'number'],
                ['label' => 'MRR Lost', 'value' => $total, 'currency' => $base],
                ['label' => 'Asked by Customers', 'value' => (string) $customers, 'currency' => null, 'type' => 'number'],
                ['label' => 'Average Days Active', 'value' => (string) ($rows === [] ? 0 : (int) round(array_sum(array_column($rows, 'days')) / count($rows))), 'currency' => null, 'type' => 'number'],
            ],
            notes: array_values(array_filter([
                "Each subscription cancelled in the period, having been active, by the business's days - a trial cancelled before it became active is not here, nor a term that ended without renewal. Asked On: the day its cancellation was asked for; Cancelled On: the day it ended; Days Active: from the day it was made active to that day, paused days among them.",
                'MRR Lost: its recurring charges as it ended. '.self::MRR,
                $unrated > 0 ? "{$unrated} in a currency without a rate today ".($unrated === 1 ? 'is' : 'are').' listed without its MRR.' : null,
            ])),
        );
    }
}
