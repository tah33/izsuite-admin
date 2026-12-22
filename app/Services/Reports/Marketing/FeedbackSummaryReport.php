<?php

namespace App\Services\Reports\Marketing;

use App\Models\User\Workspace;
use App\Services\Api\Marketing\FeedbackScores;
use App\Services\Reports\ReportTable;

/**
 * Feedback Summary (Doc 21 section 21.35 - Phase J4): the feedback given in a
 * period - how many answers, their moods, and their three scores - by what it
 * is about, by template or location, or by day, week or month; with the share
 * of the period's requests that were answered.
 */
class FeedbackSummaryReport extends FeedbackReport
{
    /** Each grouping's column heading. */
    public const GROUPS = self::PARTS;

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by     = array_key_exists($filters['group_by'] ?? '', self::GROUPS) ? $filters['group_by'] : 'about';
        $timed  = in_array($by, self::PERIODS, true);
        $rows   = $this->sorted($this->grouped($workspace, $filters, $by), $by, 'answers');
        $totals = $this->added($rows);
        $asked  = $this->scores->of($workspace, $this->narrowed($filters));
        $shown  = fn (array $row) => [
            ...array_intersect_key($row, array_flip(['group', 'answers', 'positive', 'neutral', 'negative'])),
            'share'  => $this->share($row['answers'], $totals['answers']),
            'rating' => FeedbackScores::average($row['rating_sum'], $row['rated']),
            'csat'   => $this->share($row['satisfied'], $row['csat_count']),
            'nps'    => $this->promoterScore($row),
        ];
        $total  = $shown(['group' => 'Total', ...$totals]);

        return new ReportTable(
            title: $filters['report_name'] ?? 'Feedback Summary',
            period: $this->between($filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                $this->column('answers', 'Answers', 'number'),
                ...($timed ? [] : [$this->column('share', 'Share', 'percent')]),
                $this->column('positive', 'Positive', 'number'),
                $this->column('neutral', 'Neutral', 'number'),
                $this->column('negative', 'Negative', 'number'),
                $this->column('rating', 'Average Rating', 'number'),
                $this->column('csat', 'Satisfaction Score', 'percent'),
                $this->column('nps', 'Net Promoter Score', 'number'),
            ],
            rows: array_map($shown, $rows),
            totals: $rows === [] ? [] : $total,
            summary: $this->those([
                $this->figure('Answers', $total['answers']),
                $this->figure('Response Rate', $this->share($asked['answered'], $asked['sent']), 'percent'),
                $this->figure('Average Rating', $total['rating']),
                $this->figure('Satisfaction Score', $total['csat'], 'percent'),
                $this->figure('Net Promoter Score', $total['nps']),
                $this->figure('To Follow Up', $asked['to_follow_up']),
            ]),
            notes: [
                'Feedback counts on the day it was given. It is Negative with a bad score in it - 1 or 2 stars, unsatisfied, or 0 to 6 out of 10 to recommend you - Positive when every score given is a good one, and Neutral in between; a comment alone has no mood.',
                'The Average Rating is out of 5 stars; the Satisfaction Score is the share who were satisfied or very satisfied; the Net Promoter Score, from -100 to 100, the share who would recommend you less the share who would not. Each is of those who answered that question.',
                'The Response Rate is the share answered of the requests sent in the period. Feedback given through a template\'s own link was asked of no one, and is not in it.',
                self::WHERE,
            ],
            chart: $timed ? ['label' => 'group', 'value' => 'answers'] : null,
        );
    }
}
