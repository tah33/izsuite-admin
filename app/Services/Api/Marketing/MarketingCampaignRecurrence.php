<?php

namespace App\Services\Api\Marketing;

use App\Models\User\MarketingCampaign;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Doc 21 Phase E3c: a recurring campaign's times. Each is counted from its
 * first - so many days, weeks or months on, at the same time of day in the
 * business's time zone - a month's day kept where the month has it, else its
 * last day (the 31st goes out on 28 or 29 February, then on 31 March). Its
 * end: none after its last day, nor more than its number of times.
 */
class MarketingCampaignRecurrence
{
    /**
     * $campaign's first time after $moment, in UTC - none when its end comes
     * first, it having made $made already.
     */
    public function after(MarketingCampaign $campaign, CarbonInterface $moment, string $timezone, int $made): ?CarbonImmutable
    {
        if ($campaign->repeat_times !== null && $made >= $campaign->repeat_times) {
            return null;
        }

        $from  = CarbonImmutable::instance($campaign->repeat_from)->setTimezone($timezone);
        $after = CarbonImmutable::instance($moment)->setTimezone($timezone);
        $every = max(1, (int) $campaign->repeat_every);

        // A first guess one short of the steps between them, then on until past $moment.
        $steps = 0;

        if ($after->gt($from)) {
            $between = match ($campaign->repeat_unit) {
                MarketingCampaign::DAY   => $from->diffInDays($after),
                MarketingCampaign::WEEK  => $from->diffInWeeks($after),
                MarketingCampaign::MONTH => $from->diffInMonths($after),
            };
            $steps = max(0, intdiv((int) floor($between), $every) - 1);
        }

        do {
            $at = $this->step($from, $campaign->repeat_unit, $steps * $every);
            $steps++;
        } while ($at->lte($after));

        if ($campaign->repeat_until !== null && $at->toDateString() > $campaign->repeat_until->toDateString()) {
            return null;
        }

        return $at->utc();
    }

    /** $from moved on $amount of $unit. */
    private function step(CarbonImmutable $from, string $unit, int $amount): CarbonImmutable
    {
        return match ($unit) {
            MarketingCampaign::DAY   => $from->addDays($amount),
            MarketingCampaign::WEEK  => $from->addWeeks($amount),
            MarketingCampaign::MONTH => $from->addMonthsNoOverflow($amount),
        };
    }
}
