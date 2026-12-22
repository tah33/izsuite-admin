<?php

namespace App\Services\Api\Loyalty;

use App\Models\User\Workspace;
use App\Repositories\User\CustomerGroupRepository;
use App\Repositories\User\LoyaltyCouponRepository;
use App\Repositories\User\LoyaltyMembershipRepository;
use App\Repositories\User\LoyaltyPointRepository;
use App\Repositories\User\LoyaltyProgrammeRepository;
use App\Repositories\User\LoyaltyReferralRepository;
use App\Services\Reports\ReportPeriod;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\WorkspaceAccess;
use Carbon\CarbonImmutable;

/**
 * Doc 21 Phase I3a: Loyalty now and in a period (21.4, 21.34), for its own
 * Overview, Marketing's and the Dashboard. Now: the active members and the
 * coupons running. In the period: who joined; the points issued - and taken
 * back by returns - and those redeemed - and given back; and the referrals
 * that qualified. By location a programme's own and, for a referral, its
 * sale's; coupons have none. Points are not money.
 */
class LoyaltyOverviewService
{
    public function __construct(
        protected LoyaltyMembershipRepository $memberships,
        protected LoyaltyPointRepository $points,
        protected LoyaltyCouponRepository $coupons,
        protected LoyaltyReferralRepository $referrals,
        protected LoyaltyProgrammeRepository $programmes,
        protected CustomerGroupRepository $groups,
        protected ReportPeriod $period,
        protected BusinessCalendar $calendar,
        protected WorkspaceAccess $access,
    ) {}

    /** The Overview: $input is validated (see LoyaltyOverviewRequest) - its range, and what narrows it. */
    public function overview(Workspace $workspace, array $input): array
    {
        [$from, $to] = $this->period->range($workspace, $input['range'] ?? null, $input['date_from'] ?? null, $input['date_to'] ?? null);

        return ['from' => $from, 'to' => $to, 'loyalty' => $this->figures($workspace, $from, $to, $input)];
    }

    /**
     * Its figures from $from to $to (the business's days), as $filters narrow
     * them: location_id, programme_id - the members' and points' - and
     * group_id, a customer group's customers.
     *
     * @return array{members: array{active: int, joined: int}, points: array{issued: int, taken_back: int, redeemed: int, given_back: int}, coupons: int, referrals: int}
     */
    public function figures(Workspace $workspace, string $from, string $to, array $filters = []): array
    {
        $timezone  = $this->calendar->timezone($workspace);
        $locations = $this->access->locationsAt(isset($filters['location_id']) ? (int) $filters['location_id'] : null);
        $groupId   = isset($filters['group_id']) ? (int) $filters['group_id'] : null;
        $narrowed  = ['location_ids' => $locations, 'programme_id' => $filters['programme_id'] ?? null, 'group_id' => $groupId];

        return [
            'members'   => $this->memberships->counted($workspace, $narrowed, $from, $to),
            'points'    => $this->points->moved($workspace, $narrowed, $from, $to),
            'coupons'   => $this->coupons->runningCount($workspace, $this->calendar->today($workspace)->toDateString(), $groupId),
            'referrals' => $this->referrals->converted(
                $workspace,
                CarbonImmutable::parse($from, $timezone)->startOfDay()->utc(),
                CarbonImmutable::parse($to, $timezone)->endOfDay()->utc(),
                $locations,
                $groupId,
            ),
        ];
    }

    /** What it is narrowed to: the customer groups, and the programmes the user sees that have or had members. */
    public function options(Workspace $workspace): array
    {
        return ['groups' => $this->groups->choices($workspace), 'programmes' => $this->programmes->withMembers($workspace, $this->access->locations())];
    }
}
