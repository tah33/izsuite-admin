<?php

namespace App\Services\Reports\Loyalty;

use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;

/**
 * Referral Performance (Doc 21 section 21.35 - Phase J3b): the new customers
 * referred in a period and where their referrals stand now, what their first
 * purchases came to, and the codes and points given for them - by referral
 * programme, by referrer, by where the purchase was made, or by day, week or
 * month.
 */
class ReferralPerformanceReport extends LoyaltyOfferReport
{
    /** Each grouping's column heading. */
    public const GROUPS = ['programme' => 'Programme', 'referrer' => 'Referrer', 'channel' => 'Made In', 'day' => 'Day', 'week' => 'Week', 'month' => 'Month'];

    private const COUNTED = ['referrals', 'pending', 'qualified', 'rewarded', 'disqualified', 'codes', 'points'];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by          = array_key_exists($filters['group_by'] ?? '', self::GROUPS) ? $filters['group_by'] : 'programme';
        $base        = $workspace->base_currency;
        $sees        = $this->seesSales();
        $at          = $this->narrowed($filters)['location_ids'];
        [$from, $to] = $this->instants($workspace, $filters);
        $found       = $this->offers->referrals($workspace, $from, $to, $at, $this->timed($by) ? 'part' : $by);
        $rows        = $this->sorted($this->tallied($workspace, $filters, $by, $found, self::COUNTED, ['worth'], fn (object $one) => $this->start($one, $by)), $by, 'referrals');
        $totals      = [...$this->counts($rows, self::COUNTED), ...$this->totals($rows, ['worth'])];
        $shown       = fn (array $row) => [...array_diff_key($row, $sees ? [] : ['worth' => true]), 'rate' => $this->share($row['qualified'] + $row['rewarded'], $row['referrals'])];

        return new ReportTable(
            title: $filters['report_name'] ?? 'Referral Performance',
            period: $this->between($filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                ...($by === 'referrer' ? [$this->column('code', 'Code')] : []),
                $this->column('referrals', 'Referrals', 'number'),
                $this->column('pending', 'Pending', 'number'),
                $this->column('qualified', 'To Review', 'number'),
                $this->column('rewarded', 'Rewarded', 'number'),
                $this->column('disqualified', 'Disqualified', 'number'),
                $this->column('rate', 'Conversion Rate', 'percent'),
                ...($sees ? [$this->column('worth', 'Sales', 'money', $base)] : []),
                $this->column('codes', 'Codes Given', 'number'),
                $this->column('points', 'Points Given', 'number'),
            ],
            rows: array_map($shown, $rows),
            totals: $rows === [] ? [] : ['group' => 'Total', ...$shown($totals)],
            summary: [
                $this->figure('Referrals', $totals['referrals']),
                ...($totals['referrals'] > 0 ? [['label' => 'Conversion Rate', 'value' => $shown($totals)['rate'], 'currency' => null, 'type' => 'percent']] : []),
                $this->figure('Qualified in the Period', $this->referrals->converted($workspace, $from, $to, $at)),
                ...($sees ? [$this->amount('Sales', $totals['worth'], $base)] : []),
            ],
            notes: [
                'A referral counts on the day it was made - a new customer\'s first purchase with a referrer\'s code - and as it stands now: Pending until that is paid in full and its days to wait are past; then Rewarded, or To Review; or Disqualified. The Conversion Rate is the share rewarded or to review.',
                'Qualified in the Period are those that qualified in it, whenever they were made, as Loyalty\'s Overview counts them.',
                ...($sees ? ['Sales are what those first purchases came to before tax, less their credit notes, in your base currency, those of disqualified referrals aside.'] : []),
                'Codes Given and Points Given are the rewards of both sides, the referrer and the new customer.',
            ],
            chart: $this->chart($by, 'referrals'),
        );
    }

    /** The start of $one's row: a referral programme, a referrer with their code - each leading to its page - or where the purchases were made. */
    private function start(object $one, string $by): array
    {
        return match ($by) {
            'referrer' => ['group' => $one->referrer ?? 'Removed', 'code' => $one->code ?? '', 'link' => $one->code_id ? "/loyalty/referrals/referrers/{$one->code_id}" : null],
            'channel'  => ['group' => self::CHANNELS[$one->channel] ?? $one->channel],
            default    => ['group' => $one->programme, 'link' => "/loyalty/referrals/programmes/{$one->programme_id}"],
        };
    }
}
