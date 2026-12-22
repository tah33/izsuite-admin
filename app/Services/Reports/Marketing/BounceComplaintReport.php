<?php

namespace App\Services\Reports\Marketing;

use App\Models\User\MarketingConsent;
use App\Models\User\MarketingSuppression;
use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;

/**
 * Bounce and Complaint Report (Doc 21 section 21.35 - Phase J2): what kept
 * messages from their readers in a period - the campaign e-mails the mail
 * service refused for good, and the addresses put on the suppression list as
 * a hard bounce, invalid or an abuse complaint - by which of them it was, by
 * channel, day, week or month. No one is named: the suppression list has them.
 */
class BounceComplaintReport extends MarketingReport
{
    /** Each grouping's column heading. */
    public const GROUPS = ['reason' => 'Reason', 'channel' => 'Channel', 'day' => 'Day', 'week' => 'Week', 'month' => 'Month'];

    /** Each reason, and its column in the other groupings. */
    private const REASONS = ['refused' => 'Refused E-mails', 'bounced' => 'Hard Bounces', 'invalid' => 'Invalid Addresses', 'complaint' => 'Complaints'];

    private const NOTES = [
        'Refused e-mails are the campaign e-mails the mail service would not take, their tries used up. The rest are the addresses put on the suppression list in the period for that reason: they are sent no more marketing until taken off it.',
        'What a mailbox says after the mail service took the e-mail - a later bounce, a complaint - is not told to izSuite yet: add its address to the suppression list, and it counts here.',
    ];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by      = array_key_exists($filters['group_by'] ?? '', self::GROUPS) ? $filters['group_by'] : 'reason';
        $counted = $this->found($workspace, $filters, in_array($by, self::PERIODS, true));

        return $by === 'reason' ? $this->byReason($filters, $counted) : $this->byGroup($filters, $by, $counted);
    }

    /** A row for each reason, those of the period without any too. */
    private function byReason(array $filters, array $counted): ReportTable
    {
        $names = ['refused' => 'Refused by the Mail Service', ...MarketingSuppression::REASONS];
        $rows  = [];

        foreach (array_keys(self::REASONS) as $reason) {
            $found         = array_filter($counted, fn (array $one) => $one['reason'] === $reason);
            $rows[$reason] = ['group' => $names[$reason], 'count' => array_sum(array_column($found, 'count')), 'removed' => $reason === 'refused' ? null : array_sum(array_column($found, 'removed'))];
        }

        $rows  = $this->sorted($rows, 'reason', 'count');
        $total = $this->counts($rows, ['count', 'removed']);

        return new ReportTable(
            title: $filters['report_name'] ?? 'Bounce and Complaint Report',
            period: $this->scope($filters),
            columns: [
                $this->column('group', 'Reason'),
                $this->column('count', 'Found', 'number'),
                $this->column('share', 'Share', 'percent'),
                $this->column('removed', 'Allowed Again Since', 'number'),
            ],
            rows: array_map(fn (array $row) => [...$row, 'share' => $this->share($row['count'], $total['count'])], $rows),
            totals: ['group' => 'Total', ...$total, 'share' => $total['count'] > 0 ? '100.0' : null],
            summary: $this->headline($counted),
            notes: self::NOTES,
        );
    }

    /** By channel, or every period of the range: a column for each reason. */
    private function byGroup(array $filters, string $by, array $counted): ReportTable
    {
        $blank = array_fill_keys([...array_keys(self::REASONS), 'total'], 0);
        $rows  = $this->periodRows($filters, $by, $blank);

        foreach ($counted as $one) {
            $key = $by === 'channel' ? $one['channel'] : $this->period->bucket($one['day'], $by, $filters['week_start'] ?? null);
            $rows[$key] ??= ['group' => MarketingConsent::CHANNEL_NAMES[$one['channel']] ?? $one['channel'], ...$blank];
            $rows[$key][$one['reason']] += $one['count'];
            $rows[$key]['total']        += $one['count'];
        }

        $rows = $this->sorted($rows, $by, 'total');

        return new ReportTable(
            title: $filters['report_name'] ?? 'Bounce and Complaint Report',
            period: $this->scope($filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                ...array_map(fn (string $reason, string $label) => $this->column($reason, $label, 'number'), array_keys(self::REASONS), self::REASONS),
                $this->column('total', 'Total', 'number'),
            ],
            rows: $rows,
            totals: ['group' => 'Total', ...$this->counts($rows, array_keys($blank))],
            summary: $this->headline($counted),
            notes: self::NOTES,
            chart: in_array($by, self::PERIODS, true) ? ['label' => 'group', 'value' => 'total'] : null,
        );
    }

    /** What was found in the period: by reason and channel - and day, when $timed. */
    private function found(Workspace $workspace, array $filters, bool $timed): array
    {
        [$from, $to] = $this->instants($workspace, $filters);
        $day         = fn (object $row): ?string => $timed ? $this->dayOf($workspace, $row->part) : null;

        return [
            ...$this->contacts->refused($workspace, $from, $to, $filters, $timed)->map(fn (object $row) => ['reason' => 'refused', 'channel' => 'email', 'day' => $day($row), 'count' => (int) $row->emails, 'removed' => 0])->filter(fn (array $one) => $one['count'] > 0)->all(),
            ...$this->contacts->problems($workspace, $from, $to, $timed)->map(fn (object $row) => ['reason' => $row->reason, 'channel' => $row->channel, 'day' => $day($row), 'count' => (int) $row->entries, 'removed' => (int) $row->removed])->all(),
        ];
    }

    private function headline(array $counted): array
    {
        return array_map(fn (string $reason, string $label) => [
            'label' => $label, 'value' => (string) array_sum(array_column(array_filter($counted, fn (array $one) => $one['reason'] === $reason), 'count')), 'currency' => null, 'type' => 'number',
        ], array_keys(self::REASONS), self::REASONS);
    }
}
