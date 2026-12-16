<?php

namespace App\Services\Reports\Subscriptions;

use App\Enums\DocumentType;
use App\Models\User\CustomerSubscription;
use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use App\Support\Decimal;

/**
 * New Subscriptions (Doc 20 section 20.35 - Phase J2a): the subscriptions
 * made active in a period - by hand, as a trial ended, or as an online order
 * was confirmed - and the MRR they add, at their charges now; by where each
 * came from unless by month, week or day (every period of the range, quiet
 * ones too), plan or location.
 */
class SubscriptionActivationsReport extends SubscriptionReport
{
    /** Its groupings: the first unless asked. */
    public const GROUPS = ['source' => 'Source', 'month' => 'Month', 'week' => 'Week', 'day' => 'Day', 'plan' => 'Plan', 'location' => 'Location'];

    /** Where one came from: the first that applies. */
    private const SOURCES = [
        'order'       => 'Online order',
        'quotation'   => 'Quotation',
        'sales_order' => 'Sales order',
        'opportunity' => 'Won opportunity',
        'trial'       => 'Trial',
        'manual'      => 'By hand',
    ];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by            = array_key_exists($filters['group_by'], self::GROUPS) ? $filters['group_by'] : 'source';
        $periods       = in_array($by, self::PERIODS, true);
        [$start, $end] = $this->instants($workspace, $filters);
        $made          = $this->reports->made($workspace, $start, $end, $filters);
        $values        = $this->mrr->of($workspace, $made);
        $base          = $workspace->base_currency;
        $rows          = $periods ? $this->periodRows($filters, $by, ['subscriptions' => 0, 'mrr' => '0.00']) : [];

        foreach ($made as $subscription) {
            if ($periods) {
                $key = $this->period->bucket($this->dayOf($workspace, (string) $subscription->happened_at), $by, $filters['week_start'] ?? null);

                if (! isset($rows[$key])) {
                    continue;
                }
            } else {
                [$key, $label, $link] = $by === 'source' ? $this->source($subscription) : $this->subscriptionGroup($by, $subscription);
                $rows[$key] ??= ['group' => $label, 'order' => '', 'subscriptions' => 0, 'mrr' => '0.00', 'link' => $link];
            }

            $rows[$key]['subscriptions']++;
            $rows[$key]['mrr'] = $this->add($rows[$key]['mrr'], $values[(int) $subscription->id] ?? '0');
        }

        $count   = array_sum(array_column($rows, 'subscriptions'));
        $total   = Decimal::sum(array_column($rows, 'mrr'));
        $rows    = $this->sorted(array_map(fn (array $row) => [...$row, 'share' => $this->share($row['subscriptions'], $count)], $rows), $by, 'subscriptions');
        $unrated = count(array_filter($values, fn (?string $value) => $value === null));

        return new ReportTable(
            title: $filters['report_name'] ?? 'New Subscriptions',
            period: $this->scope($filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                $this->column('subscriptions', 'Subscriptions', 'number'),
                $this->column('share', 'Share', 'percent'),
                $this->column('mrr', 'MRR Added', 'money', $base),
            ],
            rows: $rows,
            totals: $rows === [] ? [] : ['group' => 'Total', 'subscriptions' => $count, 'share' => $count > 0 ? '100.0' : null, 'mrr' => $total],
            summary: [
                ['label' => 'New Subscriptions', 'value' => (string) $count, 'currency' => null, 'type' => 'number'],
                ['label' => 'MRR Added', 'value' => $total, 'currency' => $base],
            ],
            notes: array_values(array_filter([
                "New: made active in the period - by hand, as a trial ended, or as an online order was confirmed - by the business's days. Its source is the first that applies: the online order it was bought in, the quotation or sales order it was made from, a won opportunity, its trial - or by hand.",
                'MRR Added: at their recurring charges now. '.self::MRR,
                $unrated > 0 ? "{$unrated} in a currency without a rate today ".($unrated === 1 ? 'is' : 'are').' counted without its MRR.' : null,
            ])),
            chart: $periods ? ['label' => 'group', 'value' => 'subscriptions'] : null,
        );
    }

    /** @return array{0: string, 1: string, 2: null} where it came from - the first that applies - as a group: its key, label and no page */
    private function source(object $row): array
    {
        $source = match (true) {
            $row->ecommerce_order_id !== null || $row->activation_source === CustomerSubscription::SOURCE_ORDER => 'order',
            $row->source_type === DocumentType::Quotation->value                                             => 'quotation',
            $row->source_type !== null                                                                        => 'sales_order',
            $row->opportunity_id !== null                                                                     => 'opportunity',
            $row->activation_source === CustomerSubscription::SOURCE_TRIAL                                    => 'trial',
            default                                                                                           => 'manual',
        };

        return ["source:{$source}", self::SOURCES[$source], null];
    }
}
