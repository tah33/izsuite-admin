<?php

namespace App\Services\Reports\Subscriptions;

use App\Models\User\CustomerPlan;
use App\Models\User\CustomerSubscription;
use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use App\Support\Decimal;

/**
 * Upcoming Renewals (Doc 20 section 20.35 - Phase J2b): from today - or the
 * range's first day, if later - to its end, each subscription whose term
 * ends, the soonest first, opening its page: the day its next term would
 * begin, whether it renews - by itself, confirmed by the customer - waits
 * for their confirmation, or ends, with its term or cancelled first; the
 * price its renewal takes, and its MRR.
 */
class SubscriptionRenewalsReport extends SubscriptionReport
{
    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $base    = $workspace->base_currency;
        $from    = max($filters['from'], $this->calendar->today($workspace)->toDateString());
        $due     = $from > $filters['to'] ? collect() : $this->reports->renewing($workspace, $from, $filters['to'], $filters);
        $values  = $this->mrr->of($workspace, $due);
        $rows    = [];
        $counted = ['renewing' => [0, '0.00'], 'waiting' => [0, '0.00'], 'ending' => [0, '0.00']];

        foreach ($due as $subscription) {
            [$outcome, $words, $day] = $this->outcome($subscription);
            $value                   = $values[(int) $subscription->id];
            $counted[$outcome]       = [$counted[$outcome][0] + 1, $this->add($counted[$outcome][1], $value ?? '0')];
            $rows[]                  = [
                'number'   => $subscription->number,
                'customer' => $subscription->contact_name ?? 'Removed',
                'plan'     => $this->planName($subscription->plan_name, $subscription->plan_code),
                'renews'   => $day,
                'renewal'  => $words,
                'price'    => $outcome === 'ending' ? '' : ($subscription->renewal_price === CustomerPlan::RENEWAL_PRICE_CURRENT ? "Its plan's current price" : 'Its price kept'),
                'mrr'      => $value,
                'link'     => "/subscriptions/{$subscription->id}",
            ];
        }

        // The soonest first: one cancelled before its renewal by the day it ends.
        usort($rows, fn (array $a, array $b) => $a['renews'] <=> $b['renews']);
        $unrated = count(array_filter($values, fn (?string $value) => $value === null));

        return new ReportTable(
            title: $filters['report_name'] ?? 'Upcoming Renewals',
            period: $this->scope($filters),
            columns: [
                $this->column('number', 'Subscription'),
                $this->column('customer', 'Customer'),
                $this->column('plan', 'Plan'),
                $this->column('renews', 'Renews or Ends On', 'date'),
                $this->column('renewal', 'Renewal'),
                $this->column('price', 'Price'),
                $this->column('mrr', 'MRR', 'money', $base),
            ],
            rows: $rows,
            totals: $rows === [] ? [] : ['number' => 'Total', 'mrr' => Decimal::sum(array_map(fn (array $row) => $row['mrr'] ?? '0', $rows))],
            summary: [
                ['label' => 'Renewing', 'value' => (string) $counted['renewing'][0], 'currency' => null, 'type' => 'number'],
                ['label' => 'To Confirm', 'value' => (string) $counted['waiting'][0], 'currency' => null, 'type' => 'number'],
                ['label' => 'Ending', 'value' => (string) $counted['ending'][0], 'currency' => null, 'type' => 'number'],
                ['label' => 'MRR Renewing', 'value' => $counted['renewing'][1], 'currency' => $base],
            ],
            notes: array_values(array_filter([
                $from > $filters['to'] ? 'The range is over: choose one that ends today or later, to see the terms still to end.' : null,
                "From today - or the range's first day, if later - each subscription with a term, running or paused, whose term ends in the range. Renews or Ends On: the day its next term would begin - or, its cancellation scheduled before then, the day it ends. Renewal: by itself, confirmed by the customer, waiting for their confirmation, or ending - with its term, or cancelled first. Price: whether its next term keeps its price or takes its plan's current one.",
                'MRR: at its recurring charges now, before a renewal takes its plan\'s current price. '.self::MRR,
                $unrated > 0 ? "{$unrated} in a currency without a rate today ".($unrated === 1 ? 'is' : 'are').' listed without its MRR.' : null,
            ])),
        );
    }

    /** @return array{0: string, 1: string, 2: string} whether it renews, waits for its customer's confirmation, or ends; in words; and the day it renews or ends */
    private function outcome(object $subscription): array
    {
        $renews    = substr((string) $subscription->renews_on, 0, 10);
        $cancels   = $subscription->cancels_on === null ? $renews : substr((string) $subscription->cancels_on, 0, 10);
        $confirmed = $subscription->renewed_term !== null && (int) $subscription->renewed_term === (int) $subscription->term_number;

        return match (true) {
            $subscription->status === CustomerSubscription::CANCELLATION_SCHEDULED && $cancels <= $renews => ['ending', 'Ends: cancellation scheduled', $cancels],
            $subscription->renewal === CustomerPlan::RENEWAL_AUTOMATIC                                     => ['renewing', 'By itself', $renews],
            $subscription->renewal === CustomerPlan::RENEWAL_MANUAL && $confirmed                          => ['renewing', 'Confirmed', $renews],
            $subscription->renewal === CustomerPlan::RENEWAL_MANUAL                                        => ['waiting', 'Waiting for confirmation', $renews],
            default                                                                                        => ['ending', 'Ends with its term', $renews],
        };
    }
}
