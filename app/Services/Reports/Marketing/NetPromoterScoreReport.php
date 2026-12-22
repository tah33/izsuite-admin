<?php

namespace App\Services\Reports\Marketing;

use App\Models\User\FeedbackAnswer;
use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;

/**
 * Net Promoter Score (Doc 21 section 21.35 - Phase J4): of the customers who
 * said in a period how likely they are to recommend the business, the share
 * at 9 or 10 less the share at 0 to 6 - by month, week or day, by what the
 * feedback is about, its template or location, or mark by mark.
 */
class NetPromoterScoreReport extends FeedbackReport
{
    /** Each grouping's column heading. */
    public const GROUPS = [...self::PARTS, 'score' => 'Answer'];

    private const NOTES = [
        'Asked how likely they are to recommend you, from 0 to 10: Promoters say 9 or 10, Passives 7 or 8, Detractors 0 to 6. The score is the share of Promoters less the share of Detractors, from -100 to 100, and counts on the day the feedback was given.',
        'A few answers move it a lot: compare periods with the number of answers beside them.',
        self::WHERE,
    ];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by = array_key_exists($filters['group_by'] ?? '', self::GROUPS) ? $filters['group_by'] : 'month';

        return $by === 'score' ? $this->byMark($workspace, $filters) : $this->byGroup($workspace, $filters, $by);
    }

    /** Every period of the range, or each group someone answered in. */
    private function byGroup(Workspace $workspace, array $filters, string $by): ReportTable
    {
        $timed  = in_array($by, self::PERIODS, true);
        $rows   = $this->sorted(array_filter($this->grouped($workspace, $filters, $by), fn (array $row) => $timed || $row['nps_count'] > 0), $by, 'nps_count');
        $totals = $this->added($rows);
        $shown  = fn (array $row) => [
            'group'      => $row['group'], 'answers' => $row['nps_count'],
            'promoters'  => $row['promoters'], 'passives' => $row['nps_count'] - $row['promoters'] - $row['detractors'], 'detractors' => $row['detractors'],
            'would'      => $this->share($row['promoters'], $row['nps_count']), 'would_not' => $this->share($row['detractors'], $row['nps_count']), 'nps' => $this->promoterScore($row),
        ];

        return new ReportTable(
            title: $filters['report_name'] ?? 'Net Promoter Score',
            period: $this->between($filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                $this->column('answers', 'Answers', 'number'),
                $this->column('promoters', 'Promoters', 'number'),
                $this->column('passives', 'Passives', 'number'),
                $this->column('detractors', 'Detractors', 'number'),
                $this->column('would', 'Promoters\' Share', 'percent'),
                $this->column('would_not', 'Detractors\' Share', 'percent'),
                $this->column('nps', 'Net Promoter Score', 'number'),
            ],
            rows: array_map($shown, $rows),
            totals: $rows === [] ? [] : $shown(['group' => 'Total', ...$totals]),
            summary: $this->headline($totals),
            notes: self::NOTES,
            chart: $timed ? ['label' => 'group', 'value' => 'nps'] : null,
        );
    }

    /** Each mark from 10 down to 0, and how many gave it. */
    private function byMark(Workspace $workspace, array $filters): ReportTable
    {
        $found  = $this->answers->marks($workspace, $this->narrowed($filters), 'nps');
        $totals = [
            'nps_count'  => (int) $found->sum(),
            'promoters'  => (int) $found->filter(fn ($answers, $mark) => $mark >= FeedbackAnswer::GOOD['nps'])->sum(),
            'detractors' => (int) $found->filter(fn ($answers, $mark) => $mark <= FeedbackAnswer::BAD['nps'])->sum(),
        ];
        $rows   = array_map(fn (int $mark) => [
            'group'   => (string) $mark,
            'kind'    => $mark >= FeedbackAnswer::GOOD['nps'] ? 'Promoters' : ($mark <= FeedbackAnswer::BAD['nps'] ? 'Detractors' : 'Passives'),
            'answers' => (int) $found->get($mark),
            'share'   => $this->share((int) $found->get($mark), $totals['nps_count']),
        ], range(FeedbackAnswer::TOP['nps'], 0));

        return new ReportTable(
            title: $filters['report_name'] ?? 'Net Promoter Score',
            period: $this->between($filters),
            columns: [
                $this->column('group', self::GROUPS['score']),
                $this->column('kind', 'Counts With'),
                $this->column('answers', 'Answers', 'number'),
                $this->column('share', 'Share', 'percent'),
            ],
            rows: $totals['nps_count'] > 0 ? $rows : [],
            totals: $totals['nps_count'] > 0 ? ['group' => 'Total', 'answers' => $totals['nps_count'], 'share' => '100.0'] : [],
            summary: $this->headline($totals),
            notes: self::NOTES,
        );
    }

    private function headline(array $totals): array
    {
        return $this->those([
            $this->figure('Net Promoter Score', $this->promoterScore($totals)),
            $this->figure('Answers', $totals['nps_count']),
            $this->figure('Promoters', $totals['promoters']),
            $this->figure('Detractors', $totals['detractors']),
        ]);
    }
}
