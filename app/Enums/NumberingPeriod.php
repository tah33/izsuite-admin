<?php

namespace App\Enums;

use Carbon\CarbonInterface;

/**
 * The period a document number carries - INV-2026-00001 - and how often the
 * numbers start again (Doc 11 section 21's "Year or Month Component" and
 * "Reset Rule"): None is without one, and never.
 */
enum NumberingPeriod: string
{
    case None = 'none';
    case Year = 'year';
    case FinancialYear = 'financial_year';
    case Month = 'month';

    public function label(): string
    {
        return match ($this) {
            self::None          => 'None',
            self::Year          => 'Calendar Year',
            self::FinancialYear => 'Financial Year',
            self::Month         => 'Month',
        };
    }

    /**
     * How often numbers that carry this period can start again: never, or
     * with a period they tell apart - one that restarted without that would
     * repeat an earlier number.
     *
     * @return list<self>
     */
    public function restarts(): array
    {
        return match ($this) {
            self::None          => [self::None],
            self::Year          => [self::None, self::Year],
            self::FinancialYear => [self::None, self::FinancialYear],
            self::Month         => [self::None, self::Month, self::Year, self::FinancialYear],
        };
    }

    /**
     * The part of a number dated $date that names its period: "2026",
     * "2026-27" (a financial year starting in July), "2026-10". Null for none.
     * A financial year starting in January is the calendar year.
     */
    public function key(CarbonInterface $date, int $financialYearStart): ?string
    {
        if ($this === self::FinancialYear && $financialYearStart > 1) {
            $first = $date->month >= $financialYearStart ? $date->year : $date->year - 1;

            return $first.'-'.substr((string) ($first + 1), -2);
        }

        return match ($this) {
            self::None                      => null,
            self::Year, self::FinancialYear => $date->format('Y'),
            self::Month                     => $date->format('Y-m'),
        };
    }
}
