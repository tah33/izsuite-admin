<?php

namespace App\Services\Reports\Marketing;

use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use Illuminate\Support\Str;

/**
 * Campaign Delivery (Doc 21 section 21.35 - Phase J1): a period's campaign
 * e-mails by what became of them - handed to the mail service, refused by it
 * for good, skipped as their contact was no longer to be sent them,
 * cancelled, or still queued - by campaign or journey, day, week or month; or
 * those that did not go, by why.
 */
class CampaignDeliveryReport extends MarketingReport
{
    /** Each grouping's column heading. */
    public const GROUPS = ['campaign' => 'Campaign', 'day' => 'Day', 'week' => 'Week', 'month' => 'Month', 'reason' => 'Reason'];

    /** What became of an e-mail, and its column. */
    private const STATUSES = ['sent' => 'Sent', 'failed' => 'Failed', 'skipped' => 'Skipped', 'cancelled' => 'Cancelled', 'queued' => 'Queued'];

    /** Those that did not go. */
    private const NOT_SENT = ['failed' => 'Failed', 'skipped' => 'Skipped', 'cancelled' => 'Cancelled'];

    private const NOTE = 'Sent e-mails are those the mail service took; one it refused for good, its tries used up, is Failed. A Skipped one was left out as it was about to go: its contact had unsubscribed since, say, or was at the frequency cap - grouped by Reason, the report says which.';

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by = array_key_exists($filters['group_by'] ?? '', self::GROUPS) ? $filters['group_by'] : 'campaign';

        return $by === 'reason' ? $this->byReason($workspace, $filters) : $this->byStatus($workspace, $filters, $by);
    }

    /** The period's e-mails, grouped $by, with how many have each status. */
    private function byStatus(Workspace $workspace, array $filters, string $by): ReportTable
    {
        $counted = fn (array $row) => ['emails' => array_sum(array_intersect_key($row, self::STATUSES)), 'rate' => $this->share($row['sent'], $row['sent'] + $row['failed'])];
        $rows    = $this->sorted(array_map(fn (array $row) => [...$row, ...$counted($row)], $this->counted($workspace, $filters, $by)), $by, 'emails');
        $totals  = $this->counts($rows, array_keys(self::STATUSES));
        $totals  = [...$totals, ...$counted($totals)];

        return new ReportTable(
            title: $filters['report_name'] ?? 'Campaign Delivery',
            period: $this->scope($filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                $this->column('emails', 'E-mails', 'number'),
                ...array_map(fn (string $status, string $label) => $this->column($status, $label, 'number'), array_keys(self::STATUSES), self::STATUSES),
                $this->column('rate', 'Sent Rate', 'percent'),
            ],
            rows: array_map(fn (array $row) => ['group' => $row['group'], 'emails' => $row['emails'], ...array_intersect_key($row, self::STATUSES), 'rate' => $row['rate'], 'link' => $row['link'] ?? null], $rows),
            totals: ['group' => 'Total', ...$totals],
            summary: [
                ['label' => 'Sent', 'value' => (string) $totals['sent'], 'currency' => null, 'type' => 'number'],
                ['label' => 'Sent Rate', 'value' => $totals['rate'] ?? '0.0', 'currency' => null, 'type' => 'percent'],
                ['label' => 'Did Not Go', 'value' => (string) ($totals['failed'] + $totals['skipped'] + $totals['cancelled']), 'currency' => null, 'type' => 'number'],
            ],
            notes: [
                self::NOTE.' The Sent Rate is the share of those handed to it that the mail service took.',
                'An e-mail counts on the day it went - or, one that did not, on the day it was refused, skipped, cancelled or queued.',
            ],
            chart: in_array($by, self::PERIODS, true) ? ['label' => 'group', 'value' => 'sent'] : null,
        );
    }

    /** The period's e-mails that did not go, by why. */
    private function byReason(Workspace $workspace, array $filters): ReportTable
    {
        [$from, $to] = $this->instants($workspace, $filters);
        $blank       = array_fill_keys(array_keys(self::NOT_SENT), 0);
        $rows        = [];

        foreach ($this->marketing->emails($workspace, $from, $to, $filters, 'reason')->whereIn('status', array_keys(self::NOT_SENT)) as $row) {
            $reason = $this->reason($row->status, $row->part);
            $rows[$reason] ??= ['group' => $reason, 'emails' => 0, ...$blank];
            $rows[$reason][$row->status] += (int) $row->emails;
            $rows[$reason]['emails']     += (int) $row->emails;
        }

        $rows   = $this->sorted($rows, 'reason', 'emails');
        $totals = $this->counts($rows, ['emails', ...array_keys(self::NOT_SENT)]);

        return new ReportTable(
            title: $filters['report_name'] ?? 'Campaign Delivery',
            period: $this->scope($filters),
            columns: [
                $this->column('group', 'Reason'),
                $this->column('emails', 'E-mails', 'number'),
                ...array_map(fn (string $status, string $label) => $this->column($status, $label, 'number'), array_keys(self::NOT_SENT), self::NOT_SENT),
                $this->column('share', 'Share', 'percent'),
            ],
            rows: array_map(fn (array $row) => [...$row, 'share' => $this->share($row['emails'], $totals['emails'])], $rows),
            totals: ['group' => 'Total', ...$totals, 'share' => $totals['emails'] > 0 ? '100.0' : null],
            summary: [['label' => 'Did Not Go', 'value' => (string) $totals['emails'], 'currency' => null, 'type' => 'number']],
            notes: ['What the mail service said of an e-mail it refused is on its campaign, among the recipients. Skipped ones were left out as they were about to go.'],
        );
    }

    /** Why an e-mail did not go, in the words of its campaign's page - the mail service's own, different each time, left out. */
    private function reason(string $status, ?string $why): string
    {
        return match (true) {
            $status === 'cancelled'                                   => 'Its campaign was cancelled before it went.',
            $why === null                                             => 'No reason was kept.',
            Str::startsWith($why, 'The mail service refused it')      => 'The mail service refused it.',
            default                                                   => $why,
        };
    }
}
