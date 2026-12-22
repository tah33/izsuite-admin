<?php

namespace App\Services\Reports\Marketing;

use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;

/**
 * Email Engagement (Doc 21 section 21.35 - Phase J1): of the campaign e-mails
 * that went in a period, how many were opened, clicked, led to the store and
 * ended in an unsubscribe since - each e-mail once, with its share - by
 * campaign or journey, or by the day, week or month they went.
 */
class EmailEngagementReport extends MarketingReport
{
    /** Each grouping's column heading. */
    public const GROUPS = ['campaign' => 'Campaign', 'day' => 'Day', 'week' => 'Week', 'month' => 'Month'];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by     = array_key_exists($filters['group_by'] ?? '', self::GROUPS) ? $filters['group_by'] : 'campaign';
        $rows   = array_filter($this->counted($workspace, $filters, $by), fn (array $row) => $row['sent'] > 0 || $by !== 'campaign');
        $rows   = $this->sorted($rows, $by, 'sent');
        $totals = $this->shares($this->counts($rows, ['sent', 'open', 'click', 'visit', 'unsubscribe']));

        return new ReportTable(
            title: $filters['report_name'] ?? 'Email Engagement',
            period: $this->scope($filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                $this->column('sent', 'E-mails', 'number'),
                $this->column('opened', 'Opened', 'number'),
                $this->column('open_rate', 'Open Rate', 'percent'),
                $this->column('clicked', 'Clicked', 'number'),
                $this->column('click_rate', 'Click Rate', 'percent'),
                $this->column('visited', 'Visited the Store', 'number'),
                $this->column('unsubscribed', 'Unsubscribed', 'number'),
                $this->column('unsubscribe_rate', 'Unsubscribe Rate', 'percent'),
            ],
            rows: array_map(fn (array $row) => ['group' => $row['group'], ...$this->shares($row), 'link' => $row['link'] ?? null], $rows),
            totals: ['group' => 'Total', ...$totals],
            summary: [
                ['label' => 'E-mails', 'value' => (string) $totals['sent'], 'currency' => null, 'type' => 'number'],
                ['label' => 'Open Rate', 'value' => $totals['open_rate'] ?? '0.0', 'currency' => null, 'type' => 'percent'],
                ['label' => 'Click Rate', 'value' => $totals['click_rate'] ?? '0.0', 'currency' => null, 'type' => 'percent'],
                ['label' => 'Unsubscribe Rate', 'value' => $totals['unsubscribe_rate'] ?? '0.0', 'currency' => null, 'type' => 'percent'],
            ],
            notes: [
                'The e-mails that went in the period, and what has been done with them since. Each rate is a share of those e-mails.',
                self::ESTIMATE,
                'A visit is a link of the e-mail opening your store. Unsubscribes are those made from the e-mail itself.',
            ],
            chart: in_array($by, self::PERIODS, true) ? ['label' => 'group', 'value' => 'sent'] : null,
        );
    }

    /** What was done with $row's e-mails, each with its share of them. */
    private function shares(array $row): array
    {
        return [
            'sent'             => $row['sent'],
            'opened'           => $row['open'],
            'open_rate'        => $this->share($row['open'], $row['sent']),
            'clicked'          => $row['click'],
            'click_rate'       => $this->share($row['click'], $row['sent']),
            'visited'          => $row['visit'],
            'unsubscribed'     => $row['unsubscribe'],
            'unsubscribe_rate' => $this->share($row['unsubscribe'], $row['sent']),
        ];
    }
}
