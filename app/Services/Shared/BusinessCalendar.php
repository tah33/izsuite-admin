<?php

namespace App\Services\Shared;

use App\Models\User\Location;
use App\Models\User\Workspace;
use App\Repositories\User\BusinessSettingRepository;
use App\Support\Timezone;
use Carbon\CarbonImmutable;

/**
 * A business's own calendar (Doc 14 section 14.2): what "today" is in its time
 * zone - the one in Business Settings, or the signed-in owner's own while the
 * business has never saved its settings (Doc 02's rule) - and the month its
 * financial year starts in.
 */
class BusinessCalendar
{
    public function __construct(
        private BusinessSettingRepository $businessSettingRepository,
    ) {}

    public function timezone(Workspace $workspace): string
    {
        return Timezone::resolve($this->businessSettingRepository->findFor($workspace)?->timezone, app_display_timezone());
    }

    /**
     * The time zone of $location's own clock (Doc 12 section 17), which what
     * its registers print goes by; the business's where it has none. Dates -
     * a sale's, a report's - follow the business everywhere (Doc 01).
     */
    public function timezoneAt(Workspace $workspace, ?Location $location): string
    {
        return Timezone::resolve($location?->timezone, $this->timezone($workspace));
    }

    public function today(Workspace $workspace): CarbonImmutable
    {
        return now($this->timezone($workspace))->toImmutable()->startOfDay();
    }

    /** 1 (January) to 12, as its regional settings say (Doc 11 section 5). January until the business says otherwise. */
    public function financialYearStart(Workspace $workspace): int
    {
        return $workspace->fiscal_year_start_month ?: 1;
    }
}
