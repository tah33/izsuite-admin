<?php

namespace App\Services\Reports\Loyalty;

use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;

/**
 * Coupon Usage (Doc 21 section 21.35 - Phase J3b): the sales of a period that
 * took one of Loyalty's coupons - by coupon, the codes given to one customer
 * alone together by what they were given for; by where the sale was made; or
 * by day, week or month - with what they took off and what the sales came to.
 */
class CouponUsageReport extends LoyaltyOfferReport
{
    /** Each grouping's column heading. */
    public const GROUPS = ['coupon' => 'Coupon', 'channel' => 'Taken In', 'day' => 'Day', 'week' => 'Week', 'month' => 'Month'];

    /** The codes of one customer's own, by what they were given for. */
    private const GIVEN = ['reward' => 'Codes Given for Rewards', 'journey' => 'Codes Given on Journeys', 'referral' => 'Codes Given for Referrals', 'other' => "Codes of One Customer's Own"];

    private const COUNTED = ['uses', 'voided', 'invoiced'];

    private const AMOUNTS = ['given', 'worth'];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by       = array_key_exists($filters['group_by'] ?? '', self::GROUPS) ? $filters['group_by'] : 'coupon';
        $base     = $workspace->base_currency;
        $sees     = $this->seesSales();
        $timed    = $this->timed($by);
        $asked    = [$workspace, ...$this->instants($workspace, $filters), $this->narrowed($filters)['location_ids']];
        $found    = $this->offers->uses(...[...$asked, $timed ? 'part' : $by]);
        $rows     = $this->sorted($this->tallied($workspace, $filters, $by, $found, self::COUNTED, self::AMOUNTS, fn (object $one) => $this->start($one, $by)), $by, 'uses');
        // A customer who used two coupons counts for each, and once in the total.
        $totals   = [...$this->counts($rows, self::COUNTED), ...$this->totals($rows, self::AMOUNTS), 'customers' => (int) $this->offers->uses(...$asked)->first()?->customers];
        $shown    = fn (array $row) => [
            ...array_diff_key($row, ['invoiced' => true, ...($sees ? [] : array_flip(self::AMOUNTS))]),
            'share' => $this->share($row['uses'], $totals['uses']), ...($sees ? ['average' => $this->averaged($row['worth'], $row['invoiced'])] : []),
        ];

        return new ReportTable(
            title: $filters['report_name'] ?? 'Coupon Usage',
            period: $this->between($filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                ...($by === 'coupon' ? [$this->column('code', 'Code')] : []),
                $this->column('uses', 'Uses', 'number'),
                ...($timed ? [] : [$this->column('share', 'Share', 'percent'), $this->column('customers', 'Customers', 'number')]),
                $this->column('voided', 'Voided Since', 'number'),
                ...($sees ? [$this->column('given', 'Discount Given', 'money', $base), $this->column('worth', 'Sales', 'money', $base), $this->column('average', 'Average Sale', 'money', $base)] : []),
            ],
            rows: array_map($shown, $rows),
            totals: $rows === [] ? [] : ['group' => 'Total', ...$shown($totals)],
            summary: [
                $this->figure('Uses', $totals['uses']),
                $this->figure('Customers', $totals['customers']),
                ...($sees ? [$this->amount('Discount Given', $totals['given'], $base), $this->amount('Sales', $totals['worth'], $base)] : []),
            ],
            notes: [
                'A use counts on the day its sale was made: an invoice issued, a sale at the till or an online order placed. Voided Since are those whose sale was voided or cancelled since: they are uses no more, and in no other figure.',
                ...($by === 'coupon' ? ['A code given to one customer alone - for a reward, on a journey or for a referral - is counted with the others given that way. The discount codes made in the online store are no coupons: they are in Discount and Promotion Usage.'] : []),
                ...($sees ? ['Discount Given is what the coupons took off as the sales were made: it is in your sales\' discounts already. Sales are what those sales came to before tax, less their credit notes, in your base currency - an online order from when its invoice is issued.'] : []),
            ],
            chart: $this->chart($by, 'uses'),
        );
    }

    /** The start of $one's row: a coupon with its code and its page, the codes given one way, or where sales were made. */
    private function start(object $one, string $by): array
    {
        $customers = ['customers' => (int) $one->customers];

        return match (true) {
            $by === 'channel'    => ['group' => self::CHANNELS[$one->channel] ?? $one->channel, ...$customers],
            $one->kind === 'own' => ['group' => $one->name, 'code' => $one->code, 'link' => "/loyalty/coupons/{$one->coupon_id}", ...$customers],
            default              => ['group' => self::GIVEN[$one->kind], 'code' => '', ...$customers],
        };
    }
}
