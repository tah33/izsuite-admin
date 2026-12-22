<?php

namespace App\Services\Reports\Marketing;

use App\Models\User\FeedbackAnswer;
use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;

/**
 * Customer Satisfaction Score (Doc 21 section 21.35 - Phase J4): of the
 * customers who said in a period how satisfied they were, the share who were
 * satisfied or very satisfied - by month, week or day, by what the feedback
 * is about, its template or location, or answer by answer.
 */
class CustomerSatisfactionReport extends FeedbackReport
{
    /** Each grouping's column heading. */
    public const GROUPS = [...self::PARTS, 'score' => 'Answer'];

    private const NOTES = [
        'Asked how satisfied they were, from very unsatisfied to very satisfied. The score is the share who were Satisfied or Very Satisfied, and counts on the day the feedback was given.',
        'A few answers move it a lot: compare periods with the number of answers beside them.',
        self::WHERE,
    ];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by = array_key_exists($filters['group_by'] ?? '', self::GROUPS) ? $filters['group_by'] : 'month';

        return $by === 'score' ? $this->byAnswer($workspace, $filters) : $this->byGroup($workspace, $filters, $by);
    }

    /** Every period of the range, or each group someone answered in. */
    private function byGroup(Workspace $workspace, array $filters, string $by): ReportTable
    {
        $timed  = in_array($by, self::PERIODS, true);
        $rows   = $this->sorted(array_filter($this->grouped($workspace, $filters, $by), fn (array $row) => $timed || $row['csat_count'] > 0), $by, 'csat_count');
        $totals = $this->added($rows);
        $shown  = fn (array $row) => [
            'group'   => $row['group'], 'answers' => $row['csat_count'],
            'satisfied' => $row['satisfied'], 'neither' => $row['csat_count'] - $row['satisfied'] - $row['unsatisfied'], 'unsatisfied' => $row['unsatisfied'],
            'csat'    => $this->share($row['satisfied'], $row['csat_count']),
        ];

        return new ReportTable(
            title: $filters['report_name'] ?? 'Customer Satisfaction Score',
            period: $this->between($filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                $this->column('answers', 'Answers', 'number'),
                $this->column('satisfied', 'Satisfied', 'number'),
                $this->column('neither', 'Neither', 'number'),
                $this->column('unsatisfied', 'Unsatisfied', 'number'),
                $this->column('csat', 'Satisfaction Score', 'percent'),
            ],
            rows: array_map($shown, $rows),
            totals: $rows === [] ? [] : $shown(['group' => 'Total', ...$totals]),
            summary: $this->headline($totals),
            notes: self::NOTES,
            chart: $timed ? ['label' => 'group', 'value' => 'csat'] : null,
        );
    }

    /** Each answer from Very Satisfied to Very Unsatisfied, and how many gave it. */
    private function byAnswer(Workspace $workspace, array $filters): ReportTable
    {
        $found  = $this->answers->marks($workspace, $this->narrowed($filters), 'csat');
        $totals = [
            'csat_count'  => (int) $found->sum(),
            'satisfied'   => (int) $found->filter(fn ($answers, $mark) => $mark >= FeedbackAnswer::GOOD['csat'])->sum(),
            'unsatisfied' => (int) $found->filter(fn ($answers, $mark) => $mark <= FeedbackAnswer::BAD['csat'])->sum(),
        ];
        $rows   = array_map(fn (int $mark) => [
            'group' => FeedbackAnswer::SATISFACTION[$mark], 'answers' => (int) $found->get($mark), 'share' => $this->share((int) $found->get($mark), $totals['csat_count']),
        ], range(FeedbackAnswer::TOP['csat'], 1));

        return new ReportTable(
            title: $filters['report_name'] ?? 'Customer Satisfaction Score',
            period: $this->between($filters),
            columns: [
                $this->column('group', self::GROUPS['score']),
                $this->column('answers', 'Answers', 'number'),
                $this->column('share', 'Share', 'percent'),
            ],
            rows: $totals['csat_count'] > 0 ? $rows : [],
            totals: $totals['csat_count'] > 0 ? ['group' => 'Total', 'answers' => $totals['csat_count'], 'share' => '100.0'] : [],
            summary: $this->headline($totals),
            notes: self::NOTES,
        );
    }

    private function headline(array $totals): array
    {
        return $this->those([
            $this->figure('Satisfaction Score', $this->share($totals['satisfied'], $totals['csat_count']), 'percent'),
            $this->figure('Answers', $totals['csat_count']),
            $this->figure('Satisfied', $totals['satisfied']),
            $this->figure('Unsatisfied', $totals['unsatisfied']),
        ]);
    }
}
