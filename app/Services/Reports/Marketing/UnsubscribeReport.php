<?php

namespace App\Services\Reports\Marketing;

use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use Illuminate\Support\Collection;

/**
 * Unsubscribe Report (Doc 21 section 21.35 - Phase J2): the unsubscribes of a
 * period - addresses put on the suppression list as unsubscribed - by the
 * campaign or journey whose e-mail each came through, or else by what did; by
 * how alone; or by day, week or month - and how many were taken off the list
 * since. No one is named: the suppression list has them.
 */
class UnsubscribeReport extends MarketingReport
{
    /** Each grouping's column heading. */
    public const GROUPS = ['campaign' => 'Campaign', 'source' => 'How', 'day' => 'Day', 'week' => 'Week', 'month' => 'Month'];

    /** What an unsubscribe came through, as MarketingContactReportRepository tells it. */
    private const THROUGH = [
        'campaign'      => 'Campaign E-mails',
        'feedback'      => 'E-mails Asking for Feedback',
        'cart_recovery' => 'Cart Recovery E-mails',
        'link'          => 'Another E-mail',
        'team'          => 'Recorded by Your Team',
    ];

    private const BLANK = ['unsubscribes' => 0, 'by_email' => 0, 'by_team' => 0, 'removed' => 0];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by     = array_key_exists($filters['group_by'] ?? '', self::GROUPS) ? $filters['group_by'] : 'campaign';
        $rows   = $this->sorted($this->grouped($workspace, $filters, $by), $by, 'unsubscribes');
        $totals = $this->counts($rows, array_keys(self::BLANK));

        return new ReportTable(
            title: $filters['report_name'] ?? 'Unsubscribe Report',
            period: $this->scope($filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                $this->column('unsubscribes', 'Unsubscribes', 'number'),
                $this->column('share', 'Share', 'percent'),
                $this->column('by_email', "Through an E-mail's Link", 'number'),
                $this->column('by_team', 'Recorded by Your Team', 'number'),
                $this->column('removed', 'Allowed Again Since', 'number'),
            ],
            rows: array_map(fn (array $row) => [...$row, 'share' => $this->share($row['unsubscribes'], $totals['unsubscribes'])], $rows),
            totals: ['group' => 'Total', ...$totals, 'share' => $totals['unsubscribes'] > 0 ? '100.0' : null],
            summary: [
                ['label' => 'Unsubscribes', 'value' => (string) $totals['unsubscribes'], 'currency' => null, 'type' => 'number'],
                ['label' => "Through an E-mail's Link", 'value' => (string) $totals['by_email'], 'currency' => null, 'type' => 'number'],
                ['label' => 'Allowed Again Since', 'value' => (string) $totals['removed'], 'currency' => null, 'type' => 'number'],
            ],
            notes: [
                'An unsubscribe is an address put on the suppression list as Unsubscribed: by the link in an e-mail, or by your team for someone who asked. It counts on the day it was made, whenever the e-mail went; the share of a campaign\'s e-mails that ended in one is in Email Engagement.',
                'Those taken off the list since may be sent marketing again if they have agreed to it. One purpose withdrawn, the others kept, is no unsubscribe: it is in the contact\'s consent.',
            ],
            chart: in_array($by, self::PERIODS, true) ? ['label' => 'group', 'value' => 'unsubscribes'] : null,
        );
    }

    /** The period's unsubscribes grouped $by: every period of the range, or each of what they came through. */
    private function grouped(Workspace $workspace, array $filters, string $by): array
    {
        [$from, $to] = $this->instants($workspace, $filters);
        $timed       = in_array($by, self::PERIODS, true);
        $entries     = $this->contacts->unsubscribes($workspace, $from, $to, $this->source($filters), $timed);
        $campaigns   = $by === 'campaign' ? $this->marketing->campaigns($entries->pluck('campaign_id')->filter()->unique()->values()->all()) : collect();
        $rows        = $this->periodRows($filters, $by, self::BLANK);

        foreach ($entries as $entry) {
            [$key, $name, $link] = $timed
                ? [$this->period->bucket($this->dayOf($workspace, $entry->part), $by, $filters['week_start'] ?? null), '', null]
                : $this->through($entry, $campaigns, $filters);
            $count = (int) $entry->entries;
            $rows[$key] ??= ['group' => $name, 'link' => $link, ...self::BLANK];
            $rows[$key]['unsubscribes']                                          += $count;
            $rows[$key][$entry->through === 'team' ? 'by_team' : 'by_email']     += $count;
            $rows[$key]['removed']                                               += (int) $entry->removed;
        }

        return $rows;
    }

    /** What $entry came through: its campaign or journey, of $campaigns, or the kind of e-mail - or the team. */
    private function through(object $entry, Collection $campaigns, array $filters): array
    {
        $campaign = $entry->campaign_id ? $campaigns->get($entry->campaign_id) : null;

        return $campaign ? $this->sourceOf($campaign, $filters) : [$entry->through, self::THROUGH[$entry->through] ?? self::THROUGH['link'], null];
    }
}
