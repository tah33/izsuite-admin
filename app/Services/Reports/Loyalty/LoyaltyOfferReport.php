<?php

namespace App\Services\Reports\Loyalty;

use App\Models\User\Workspace;
use App\Repositories\User\ExpenseReportRepository;
use App\Repositories\User\LoyaltyOfferReportRepository;
use App\Repositories\User\LoyaltyReferralRepository;
use App\Repositories\User\LoyaltyReportRepository;
use App\Repositories\User\PurchaseReportRepository;
use App\Repositories\User\SalesReportRepository;
use App\Services\Reports\ReportPeriod;
use App\Services\Reports\SalesFigures;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\WorkspaceAccess;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * One of Loyalty's reports on what it gives customers (Doc 21 section 21.35 -
 * Phase J3b): its coupons, rewards, gift cards and referrals. What happened in
 * a period counts by the business's days, at the location of its sale. What
 * sales came to shows only with Sales' values.
 */
abstract class LoyaltyOfferReport extends LoyaltyReport
{
    public function __construct(
        SalesReportRepository $sales,
        SalesFigures $figures,
        ReportPeriod $period,
        PurchaseReportRepository $purchases,
        ExpenseReportRepository $expenses,
        LoyaltyReportRepository $loyalty,
        BusinessCalendar $calendar,
        WorkspaceAccess $access,
        protected LoyaltyOfferReportRepository $offers,
        protected LoyaltyReferralRepository $referrals,
    ) {
        parent::__construct($sales, $figures, $period, $purchases, $expenses, $loyalty, $calendar, $access);
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} the first and last moments of the period's business days, in UTC */
    protected function instants(Workspace $workspace, array $filters): array
    {
        $zone = $this->calendar->timezone($workspace);

        return [CarbonImmutable::parse($filters['from'], $zone)->startOfDay()->utc(), CarbonImmutable::parse($filters['to'], $zone)->endOfDay()->utc()];
    }

    /** Whether $by is a day, week or month: the database then counts by the minute, and tallied() by the business's days. */
    protected function timed(string $by): bool
    {
        return in_array($by, self::PERIODS, true);
    }

    /**
     * A report's rows by $by, unsorted: one for each of $found, begun as
     * $start names it, or one for every period of the range, with what
     * $found's minutes come to in it. $counts are whole numbers; $amounts are
     * money, each to the cent.
     *
     * @param  callable(object): array  $start
     */
    protected function tallied(Workspace $workspace, array $filters, string $by, Collection $found, array $counts, array $amounts, callable $start): array
    {
        $blank = [...array_fill_keys($counts, 0), ...array_fill_keys($amounts, '0.00')];
        $rows  = $this->periodRows($filters, $by, $blank);
        $zone  = $this->calendar->timezone($workspace);

        foreach ($found as $index => $one) {
            $key = $this->timed($by) ? $this->period->bucket(CarbonImmutable::parse($one->part, 'UTC')->setTimezone($zone)->toDateString(), $by, $filters['week_start'] ?? null) : "row:{$index}";
            $rows[$key] ??= [...$start($one), ...$blank];

            foreach ($counts as $count) {
                $rows[$key][$count] += (int) $one->{$count};
            }

            foreach ($amounts as $amount) {
                $rows[$key][$amount] = $this->add($rows[$key][$amount], $this->cents($one->{$amount}));
            }
        }

        return $rows;
    }

    /** An amount the database added up, to the cent. */
    protected function cents(mixed $amount): string
    {
        return Decimal::round(Decimal::of($amount));
    }

    /** A headline figure that is money, in the base currency unless told another. */
    protected function amount(string $label, string $value, string $currency): array
    {
        return ['label' => $label, 'value' => $value, 'currency' => $currency];
    }

    /** The chart of a report by day, week or month: its $value. */
    protected function chart(string $by, string $value): ?array
    {
        return $this->timed($by) ? ['label' => 'group', 'value' => $value] : null;
    }
}
