<?php

namespace App\Services\Reports\Marketing;

use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use Illuminate\Support\Collection;

/**
 * Audience Growth (Doc 21 section 21.35 - Phase J2): how the business's
 * marketing contacts - those who agreed to marketing on some channel and may
 * be sent it there - have grown over a period: by month, week or day how many
 * joined and left, and how many there were at its end; or by how those who
 * joined agreed. As many now as on Marketing's Overview.
 */
class AudienceGrowthReport extends MarketingReport
{
    /** Each grouping's column heading. */
    public const GROUPS = ['month' => 'Month', 'week' => 'Week', 'day' => 'Day', 'source' => 'How They Agreed'];

    /** Where a consent came from, as a contact's consent names it. */
    private const SOURCES = [
        'web_form' => 'Website Form', 'in_person' => 'In Person', 'phone' => 'Phone Call', 'email' => 'E-mail', 'paper' => 'Paper Form', 'event' => 'Event', 'import' => 'Import', 'other' => 'Other',
    ];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by      = array_key_exists($filters['group_by'] ?? '', self::GROUPS) ? $filters['group_by'] : 'month';
        $today   = $this->calendar->today($workspace)->toDateString();
        $members = $this->contacts->membership($workspace, $today)->map(fn (object $row) => [
            'joined' => $this->dayOf($workspace, $row->joined), 'left' => $row->left_at === null ? null : $this->dayOf($workspace, $row->left_at), 'source' => $row->source, 'contacts' => (int) $row->contacts,
        ]);
        $within  = fn (?string $day): bool => $day !== null && $day >= $filters['from'] && $day <= $filters['to'];
        $joined  = $members->filter(fn (array $one) => $within($one['joined']))->sum('contacts');
        $left    = $members->filter(fn (array $one) => $within($one['left']))->sum('contacts');
        $summary = [
            ['label' => 'Marketing Contacts Now', 'value' => (string) $members->whereNull('left')->sum('contacts'), 'currency' => null, 'type' => 'number'],
            ['label' => 'Joined', 'value' => (string) $joined, 'currency' => null, 'type' => 'number'],
            ['label' => 'Left', 'value' => (string) $left, 'currency' => null, 'type' => 'number'],
            ['label' => 'Net Growth', 'value' => (string) ($joined - $left), 'currency' => null, 'type' => 'number'],
        ];

        return $by === 'source' ? $this->bySource($filters, $members->filter(fn (array $one) => $within($one['joined'])), $summary) : $this->byPeriod($filters, $by, $today, $members, $summary);
    }

    /** Each period of the range that has begun: who joined and left in it, and how many marketing contacts there were at its end. */
    private function byPeriod(array $filters, string $by, string $today, Collection $members, array $summary): ReportTable
    {
        $rows   = array_filter($this->periodRows($filters, $by, ['joined' => 0, 'left' => 0]), fn (string $key) => $this->period->bounds($key, $by, $filters['from'], $filters['to'])[0] <= $today, ARRAY_FILTER_USE_KEY);
        $before = 0;

        foreach ($members as $one) {
            foreach (['joined' => 1, 'left' => -1] as $moment => $sign) {
                $day = $one[$moment];

                if ($day === null || $day > $filters['to']) {
                    continue;
                }

                if ($day < $filters['from']) {
                    $before += $sign * $one['contacts'];
                } else {
                    $rows[$this->period->bucket($day, $by, $filters['week_start'] ?? null)][$moment] += $one['contacts'];
                }
            }
        }

        $rows  = $this->sorted($rows, $by, 'joined');
        $count = $before;

        foreach ($rows as $i => $row) {
            $count   += $row['joined'] - $row['left'];
            $rows[$i] = [...$row, 'net' => $row['joined'] - $row['left'], 'contacts' => $count];
        }

        return new ReportTable(
            title: $filters['report_name'] ?? 'Audience Growth',
            period: $this->between($filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                $this->column('joined', 'Joined', 'number'),
                $this->column('left', 'Left', 'number'),
                $this->column('net', 'Net Growth', 'number'),
                $this->column('contacts', 'Marketing Contacts', 'number'),
            ],
            rows: $rows,
            totals: $rows === [] ? [] : ['group' => 'Total', ...$this->counts($rows, ['joined', 'left', 'net']), 'contacts' => $count],
            summary: $summary,
            notes: [
                ...$this->meaning(),
                'Marketing Contacts are how many there were at the end of each period.',
            ],
            chart: ['label' => 'group', 'value' => 'contacts'],
        );
    }

    /** Those who joined in the period, by where their first consent came from. */
    private function bySource(array $filters, Collection $joined, array $summary): ReportTable
    {
        $rows = [];

        foreach ($joined as $one) {
            $rows[$one['source']] ??= ['group' => self::SOURCES[$one['source']] ?? self::SOURCES['other'], 'joined' => 0, 'left' => 0];
            $rows[$one['source']]['joined'] += $one['contacts'];
            $rows[$one['source']]['left']   += $one['left'] === null ? 0 : $one['contacts'];
        }

        $rows   = $this->sorted($rows, 'source', 'joined');
        $totals = $this->counts($rows, ['joined', 'left']);
        $figure = fn (array $row) => [...$row, 'share' => $this->share($row['joined'], $totals['joined']), 'still' => $row['joined'] - $row['left']];

        return new ReportTable(
            title: $filters['report_name'] ?? 'Audience Growth',
            period: $this->between($filters),
            columns: [
                $this->column('group', self::GROUPS['source']),
                $this->column('joined', 'Joined', 'number'),
                $this->column('share', 'Share', 'percent'),
                $this->column('left', 'Left Since', 'number'),
                $this->column('still', 'Marketing Contacts Now', 'number'),
            ],
            rows: array_map($figure, $rows),
            totals: ['group' => 'Total', ...$figure($totals)],
            summary: $summary,
            notes: [...$this->meaning(), 'How they agreed is where their first consent came from. Left Since are those of them who have left, in the period or after it.'],
        );
    }

    /** Who a marketing contact is, and when one joins and leaves. */
    private function meaning(): array
    {
        return [
            'A marketing contact has agreed to marketing on some channel and may be sent it there, as on Marketing\'s Overview. One joins on the day of its first consent - as confirmed, where that is asked - and leaves on the day it can no longer be reached: unsubscribed, its last consent withdrawn or expired, or put on the suppression list.',
            'The contacts you have now are counted: one archived or merged since is not, and one who left and came back counts from the day it first agreed.',
        ];
    }
}
