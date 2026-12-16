<?php

namespace App\Services\Reports\Subscriptions;

use App\Models\User\CustomerSubscriptionChange;
use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use App\Support\Decimal;

/**
 * Credits and Refunds (Doc 20 section 20.35 - Phase J3b): the credit notes
 * of the Subscriptions app's invoices issued in a period - made by it for a
 * cancellation's unused days, a pause's or a change's, or by hand in Sales -
 * by month unless by week, customer or what made them, and what became of
 * them: applied to invoices, refunded, or left as credit; each in the base
 * currency at its own rate.
 */
class SubscriptionCreditsReport extends SubscriptionReport
{
    /** Its groupings: the first unless asked. */
    public const GROUPS = ['month' => 'Month', 'week' => 'Week', 'customer' => 'Customer', 'reason' => 'Reason'];

    /** What made a credit note, as Reason says it. */
    private const REASONS = [
        'cancellation' => 'Cancellation', 'pause' => 'Pause', CustomerSubscriptionChange::UPGRADE => 'Upgrade', CustomerSubscriptionChange::DOWNGRADE => 'Downgrade',
        CustomerSubscriptionChange::KIND_PLAN => 'Plan change', CustomerSubscriptionChange::KIND_QUANTITY => 'Quantity or add-on change',
        CustomerSubscriptionChange::KIND_PRICE => 'Price change', 'sales' => 'Made in Sales',
    ];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by      = array_key_exists($filters['group_by'], self::GROUPS) ? $filters['group_by'] : 'month';
        $base    = $workspace->base_currency;
        $app     = $this->appId($workspace);
        $notes   = $app === null ? collect() : $this->reports->creditNotes($workspace, $app, $filters['from'], $filters['to'], $filters);
        $origins = $this->reports->creditOrigins($workspace, $notes->map(fn (object $note) => (int) $note->id)->all());
        $blank   = ['notes' => 0, 'credited' => '0.00', 'applied' => '0.00', 'refunded' => '0.00', 'left' => '0.00'];
        $rows    = $this->periodRows($filters, $by, $blank);

        foreach ($notes as $note) {
            [$key, $label, $order, $link] = $this->group($filters, $by, $note, $this->reason($origins[(int) $note->id] ?? null));
            $rows[$key]           ??= ['group' => $label, 'order' => $order, ...$blank, 'link' => $link];
            $rows[$key]['notes']++;
            $rows[$key]['credited'] = $this->add($rows[$key]['credited'], Decimal::round(Decimal::of($note->base_grand_total)));
            // Applied to its own invoice, or to others.
            $rows[$key]['applied']  = $this->add($rows[$key]['applied'], $this->figures->base(bcadd(Decimal::of($note->applied_amount), Decimal::of($note->allocated_amount), 2), $note->exchange_rate));
            $rows[$key]['refunded'] = $this->add($rows[$key]['refunded'], $this->figures->base($note->refunded_amount, $note->exchange_rate));
            $rows[$key]['left']     = $this->add($rows[$key]['left'], $this->figures->base($note->balance_due, $note->exchange_rate));
        }

        $rows   = $this->sorted($rows, $by, 'credited');
        $totals = $this->totals($rows, ['credited', 'applied', 'refunded', 'left']);
        $count  = array_sum(array_column($rows, 'notes'));

        return new ReportTable(
            title: $filters['report_name'] ?? 'Credits and Refunds',
            period: $this->scope($filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                $this->column('notes', 'Credit Notes', 'number'),
                $this->column('credited', 'Credited', 'money', $base),
                $this->column('applied', 'Applied', 'money', $base),
                $this->column('refunded', 'Refunded', 'money', $base),
                $this->column('left', 'Left as Credit', 'money', $base),
            ],
            rows: $rows,
            totals: $rows === [] ? [] : ['group' => 'Total', 'notes' => $count, ...$totals],
            summary: [
                ['label' => 'Credit Notes', 'value' => (string) $count, 'currency' => null, 'type' => 'number'],
                ['label' => 'Credited', 'value' => $totals['credited'], 'currency' => $base],
                ['label' => 'Refunded', 'value' => $totals['refunded'], 'currency' => $base],
                ['label' => 'Left as Credit', 'value' => $totals['left'], 'currency' => $base],
            ],
            notes: [
                "Each credit note of an invoice Subscriptions made, issued and dated in the period - made by Subscriptions for a cancellation's unused days, a pause's days or a change's, or by hand in Sales - tax included, in the base currency at its own rate. Reason: what made it - a plan change an upgrade or a downgrade as it was made.",
                'Applied: what came off its invoice or others; Refunded: what was paid back; Left as Credit: what is left to use - each as it stands today.',
            ],
            chart: in_array($by, self::PERIODS, true) ? ['label' => 'group', 'value' => 'credited'] : null,
        );
    }

    /** What made a credit note - $origin, as creditOrigins() tells it - a key of REASONS. */
    private function reason(?array $origin): string
    {
        return match (true) {
            $origin === null                                    => 'sales',
            $origin[0] === CustomerSubscriptionChange::KIND_PLAN => in_array($origin[1], [CustomerSubscriptionChange::UPGRADE, CustomerSubscriptionChange::DOWNGRADE], true) ? $origin[1] : $origin[0],
            default                                             => array_key_exists($origin[0], self::REASONS) ? $origin[0] : 'sales',
        };
    }

    /** @return array{0: string, 1: string, 2: string, 3: ?string} where a credit note falls grouped $by: its key, label, where it sorts and the page it opens */
    private function group(array $filters, string $by, object $note, string $reason): array
    {
        if (in_array($by, self::PERIODS, true)) {
            $key = $this->period->bucket((string) $note->document_date, $by, $filters['week_start'] ?? null);

            return [$key, $this->period->label($key, $by, $filters['date_format'] ?? null), $key, null];
        }

        return $by === 'customer'
            ? ['customer:'.($note->contact_id ?? 0), $note->contact_name ?? 'Removed', '', $note->contact_name !== null ? "/contacts/{$note->contact_id}" : null]
            : ["reason:{$reason}", self::REASONS[$reason], '', null];
    }
}
