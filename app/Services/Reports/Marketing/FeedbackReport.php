<?php

namespace App\Services\Reports\Marketing;

use App\Models\User\FeedbackRequest;
use App\Models\User\Workspace;
use App\Repositories\User\ExpenseReportRepository;
use App\Repositories\User\FeedbackAnswerRepository;
use App\Repositories\User\FeedbackTemplateRepository;
use App\Repositories\User\LocationRepository;
use App\Repositories\User\PurchaseReportRepository;
use App\Repositories\User\SalesReportRepository;
use App\Services\Api\Marketing\FeedbackScores;
use App\Services\Reports\Concerns\GroupsByPeriod;
use App\Services\Reports\Report;
use App\Services\Reports\ReportPeriod;
use App\Services\Reports\SalesFigures;

/**
 * One of Marketing's reports on the feedback customers gave (Doc 21 section
 * 21.35 - Phase J4): the answers given on the days of a period, at the user's
 * locations or the one chosen - those the Feedback page counts, scored as it
 * scores them (FeedbackScores). Who gave them, and their words, are told
 * there alone.
 */
abstract class FeedbackReport extends Report
{
    // Its rows by period, every one of the range, or biggest first.
    use GroupsByPeriod;

    /** What each of them can be grouped by besides its own, with the column's heading. */
    protected const PARTS = ['month' => 'Month', 'week' => 'Week', 'day' => 'Day', 'about' => 'About', 'template' => 'Template', 'location' => 'Location'];

    protected const WHERE = 'Who answered, and what they wrote, is in Marketing → Feedback.';

    /** What is added up of each group's answers. */
    private const FIGURES = ['answers', 'positive', 'neutral', 'negative', 'rated', 'rating_sum', 'csat_count', 'satisfied', 'unsatisfied', 'nps_count', 'promoters', 'detractors'];

    public function __construct(
        SalesReportRepository $sales,
        SalesFigures $figures,
        ReportPeriod $period,
        PurchaseReportRepository $purchases,
        ExpenseReportRepository $expenses,
        protected FeedbackAnswerRepository $answers,
        protected FeedbackTemplateRepository $templates,
        protected FeedbackScores $scores,
        protected LocationRepository $locations,
    ) {
        parent::__construct($sales, $figures, $period, $purchases, $expenses);
    }

    /** What the answers are narrowed to: the period, the user's locations and the one chosen. */
    protected function narrowed(array $filters): array
    {
        return array_intersect_key($filters, array_flip(['from', 'to', 'location_ids', 'location_id']));
    }

    /**
     * The period's answers added up by $by: what each group is called, with
     * its figures - every day, week or month of the range, those without any
     * too.
     *
     * @return array<string, array<string, mixed>> by the group's key
     */
    protected function grouped(Workspace $workspace, array $filters, string $by): array
    {
        $timed = in_array($by, self::PERIODS, true);
        $found = $this->answers->figuresBy($workspace, $this->narrowed($filters), $timed ? 'day' : $by);
        $names = $this->names($workspace, $by, $found->pluck('part')->filter()->all());
        $blank = array_fill_keys(self::FIGURES, 0);
        $rows  = $this->periodRows($filters, $by, $blank);

        foreach ($found as $one) {
            $key = $timed ? $this->period->bucket($one->part, $by, $filters['week_start'] ?? null) : (string) $one->part;
            $rows[$key] ??= ['group' => $names[$one->part] ?? ($by === 'location' ? 'No Location' : 'Another'), ...$blank];

            foreach (self::FIGURES as $figure) {
                $rows[$key][$figure] += (int) $one->{$figure};
            }
        }

        return $rows;
    }

    /** $rows' figures added up. */
    protected function added(array $rows): array
    {
        return collect(self::FIGURES)->mapWithKeys(fn (string $figure) => [$figure => array_sum(array_column($rows, $figure))])->all();
    }

    /** The Net Promoter Score of the answers $row adds up - none of none. */
    protected function promoterScore(array $row): ?int
    {
        return FeedbackScores::netPromoter($row['promoters'], $row['detractors'], $row['nps_count']);
    }

    /** A headline figure that is no money - left out by those() when there is none. */
    protected function figure(string $label, int|string|null $value, string $type = 'number'): array
    {
        return ['label' => $label, 'value' => $value === null ? null : (string) $value, 'currency' => null, 'type' => $type];
    }

    /** The headline figures of $figures there are: a score no one gave is not told. */
    protected function those(array $figures): array
    {
        return array_values(array_filter($figures, fn (array $figure) => $figure['value'] !== null));
    }

    /** What the groups $keys of $by are called: what feedback can be about, or the business's templates and locations. */
    private function names(Workspace $workspace, string $by, array $keys): array
    {
        return match ($by) {
            'about'    => FeedbackRequest::ABOUT,
            'template' => $this->templates->namesFor($workspace, $keys),
            'location' => $this->locations->namesFor($workspace, $keys),
            default    => [],
        };
    }
}
