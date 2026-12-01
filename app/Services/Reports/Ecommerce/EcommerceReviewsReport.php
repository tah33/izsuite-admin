<?php

namespace App\Services\Reports\Ecommerce;

use App\Models\User\EcommerceReview;
use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use App\Support\Decimal;

/**
 * Product Review Summary (Doc 19 section 19.41 - Phase J5b): the product
 * reviews written in a period - by the business's days - at the storefronts
 * of the user's locations, by product, each where it stands now: how many,
 * the average rating of those the store shows (published, or reported and
 * still shown) as its stars show it, how many it shows, wait for
 * moderation, were reported, rejected and archived, and how many rated it
 * one or two stars. The most reviewed first. Under Moderate Reviews.
 */
class EcommerceReviewsReport extends EcommerceReport
{
    private const BLANK = ['reviews' => 0, 'shown' => 0, 'stars' => 0, 'waiting' => 0, 'reported' => 0, 'rejected' => 0, 'archived' => 0, 'low' => 0];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        [$from, $to] = $this->instants($workspace, $filters);
        $rows        = [];

        foreach ($this->ecommerce->reviews($workspace, $from, $to, $filters) as $review) {
            $key  = "product:{$review->catalog_product_id}";
            $rows[$key] ??= ['group' => $review->title, ...self::BLANK];
            $rows[$key]['reviews']++;
            $rows[$key]['low'] += $review->rating <= 2 ? 1 : 0;

            if (in_array($review->status, EcommerceReview::SHOWN, true)) {
                $rows[$key]['shown']++;
                $rows[$key]['stars'] += (int) $review->rating;
            }

            match ($review->status) {
                EcommerceReview::PENDING  => $rows[$key]['waiting']++,
                EcommerceReview::REPORTED => $rows[$key]['reported']++,
                EcommerceReview::REJECTED => $rows[$key]['rejected']++,
                EcommerceReview::ARCHIVED => $rows[$key]['archived']++,
                default                   => null,
            };
        }

        $totals = $this->rated(['group' => 'Total', ...array_map(fn (string $key) => array_sum(array_column($rows, $key)), array_combine(array_keys(self::BLANK), array_keys(self::BLANK)))]);
        $rows   = $this->sorted(array_map(fn (array $row) => $this->rated($row), $rows), 'product', 'reviews');

        return new ReportTable(
            title: $filters['report_name'] ?? 'Product Review Summary',
            period: $this->scope($filters),
            columns: [
                $this->column('group', 'Product'),
                $this->column('reviews', 'Reviews', 'number'),
                $this->column('rating', 'Average Rating', 'number'),
                $this->column('shown', 'Shown', 'number'),
                $this->column('waiting', 'Waiting', 'number'),
                $this->column('reported', 'Reported', 'number'),
                $this->column('rejected', 'Rejected', 'number'),
                $this->column('archived', 'Archived', 'number'),
                $this->column('low', 'One or Two Stars', 'number'),
            ],
            rows: $rows,
            totals: $totals,
            notes: [
                "The product reviews written in the period, by the business's days, each where it stands now. The Average Rating is that of those the store shows - published, or reported and still shown - out of five; Waiting counts those held for moderation.",
                'One or Two Stars counts every review written with that few, shown or not.',
            ],
        );
    }

    /** A row's - or the totals' - average rating of those shown, to one place; the stars summed to get it, dropped. */
    private function rated(array $row): array
    {
        return [...array_diff_key($row, ['stars' => true]), 'rating' => $row['shown'] > 0 ? Decimal::round(bcdiv((string) $row['stars'], (string) $row['shown'], 4), 1) : null];
    }
}
