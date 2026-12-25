<?php

namespace App\Services\Api\Billing;

use App\Models\Billing\Package;
use App\Models\Billing\PackageVersion;
use App\Models\User\Location;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use App\Repositories\User\LocationRepository;
use App\Repositories\User\WorkspaceMemberRepository;
use App\Services\Api\Locations\LocationService;
use App\Services\Api\Members\MemberService;
use App\Services\Api\Members\MemberStatusService;
use App\Services\User\Workspaces\PlanLimits;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Who and what stays active within a plan's user and location limits (Doc 12
 * section 25, Doc 13 section 14): what a business has over them, the Business
 * Owner's choice held to them, and the rest switched off - users suspended,
 * invitations withdrawn, locations made inactive. The owner always stays, and
 * so does the Primary Location.
 *
 * The owner chooses once the business is over its plan (OverLimitService), or
 * ahead of a move that will take it there (ComingLimitsService).
 */
class OverLimitChoice
{
    public function __construct(
        protected PlanLimits $planLimits,
        protected WorkspaceMemberRepository $memberRepository,
        protected LocationRepository $locationRepository,
        protected MemberStatusService $memberStatusService,
        protected MemberService $memberService,
        protected LocationService $locationService,
    ) {}

    /**
     * What is over a limit of $terms, to choose from: the users - active and
     * invited, the owner first - and the active locations, the Primary first,
     * each with its limit. A limit not passed comes as null.
     *
     * @return array{users: ?array{limit: int, members: Collection}, locations: ?array{limit: int, locations: Collection}}
     */
    public function over(Workspace $workspace, Package|PackageVersion|null $terms): array
    {
        $over = fn (int $used, ?int $limit) => PlanLimits::count($used, $limit)['state'] === 'over';

        return [
            'users'     => $over($this->planLimits->users($workspace), $terms?->user_limit)
                ? ['limit' => $terms->user_limit, 'members' => $this->memberRepository->countedFor($workspace)]
                : null,
            'locations' => $over($this->planLimits->locations($workspace), $terms?->location_limit)
                ? ['limit' => $terms->location_limit, 'locations' => $this->locationRepository->activeFor($workspace)]
                : null,
        ];
    }

    /**
     * Who and what goes when $memberIds and $locationIds stay, of what is
     * $over; refused, on its own field, past a limit of $plan ("Your plan",
     * "Billing Starter").
     *
     * @return array{0: Collection<int, WorkspaceMember>, 1: Collection<int, Location>}
     */
    public function off(Workspace $workspace, array $over, array $memberIds, array $locationIds, string $plan): array
    {
        return [
            $over['users'] ? $this->leaving($workspace, $over['users'], array_map('intval', $memberIds), $plan) : collect(),
            $over['locations'] ? $this->closing($over['locations'], array_map('intval', $locationIds), $plan) : collect(),
        ];
    }

    /** Switches $leaving and $closing off, all or none, each logged as it would be done by hand; answers with what was done - "suspended 1 user". */
    public function switchOff(Workspace $workspace, User $actor, Collection $leaving, Collection $closing): string
    {
        DB::transaction(function () use ($workspace, $actor, $leaving, $closing) {
            foreach ($leaving as $member) {
                $member->status === WorkspaceMember::ACTIVE
                    ? $this->memberStatusService->suspend($workspace, $actor, $member->id)
                    : $this->memberService->cancel($workspace, $member->id);
            }

            foreach ($closing as $location) {
                $this->locationService->turnOff($location);
            }
        });

        [$suspended, $withdrawn] = $this->counts($leaving);

        return implode(', ', array_filter([
            $suspended ? trans_choice('suspended :count user|suspended :count users', $suspended) : null,
            $withdrawn ? trans_choice('withdrew :count invitation|withdrew :count invitations', $withdrawn) : null,
            $closing->count() ? trans_choice('made :count location inactive|made :count locations inactive', $closing->count()) : null,
        ]));
    }

    /** What becomes of $leaving and $closing, said beforehand: "1 user is suspended and 2 locations become inactive". */
    public function fate(Collection $leaving, Collection $closing): string
    {
        [$suspended, $withdrawn] = $this->counts($leaving);

        return Arr::join(array_filter([
            $suspended ? trans_choice(':count user is suspended|:count users are suspended', $suspended) : null,
            $withdrawn ? trans_choice(':count invitation is withdrawn|:count invitations are withdrawn', $withdrawn) : null,
            $closing->count() ? trans_choice(':count location becomes inactive|:count locations become inactive', $closing->count()) : null,
        ]), ', ', ' and ');
    }

    /** @return array{0: int, 1: int} the active users of $leaving, and the invitations */
    private function counts(Collection $leaving): array
    {
        $active = $leaving->where('status', WorkspaceMember::ACTIVE)->count();

        return [$active, $leaving->count() - $active];
    }

    /** The users not kept: every counted one but the owner and those chosen - no more than the limit stay. */
    private function leaving(Workspace $workspace, array $users, array $chosen, string $plan): Collection
    {
        $members = $users['members'];
        $unknown = array_diff($chosen, $members->pluck('id')->all());

        if ($unknown) {
            throw ValidationException::withMessages(['member_ids' => 'Choose from the users listed.']);
        }

        $others  = $members->reject(fn (WorkspaceMember $member) => $member->isOwnerOf($workspace));
        $kept    = $others->whereIn('id', $chosen);

        // The owner always stays, and takes one of the places.
        if ($kept->count() + 1 > $users['limit']) {
            $room = $users['limit'] - 1;

            throw ValidationException::withMessages(['member_ids' => match ($room) {
                0       => "{$plan} includes one user - you, the owner - so nobody else can stay active.",
                1       => "{$plan} includes 2 users, you among them: choose one other.",
                default => "{$plan} includes {$users['limit']} users, you among them: choose no more than {$room} others.",
            }]);
        }

        return $others->whereNotIn('id', $chosen)->values();
    }

    /** The locations not kept: every active one but the Primary and those chosen - no more than the limit stay. */
    private function closing(array $locations, array $chosen, string $plan): Collection
    {
        $active  = $locations['locations'];
        $unknown = array_diff($chosen, $active->pluck('id')->all());

        if ($unknown) {
            throw ValidationException::withMessages(['location_ids' => 'Choose from the locations listed.']);
        }

        $kept    = $active->filter(fn (Location $location) => $location->is_primary || in_array($location->id, $chosen, true));

        if ($kept->count() > $locations['limit']) {
            throw ValidationException::withMessages(['location_ids' => match ($locations['limit']) {
                1       => "{$plan} includes one location: only the Primary Location stays active.",
                2       => "{$plan} includes 2 locations, the Primary among them: choose one other.",
                default => "{$plan} includes {$locations['limit']} locations, the Primary among them: choose no more than ".($locations['limit'] - 1).' others.',
            }]);
        }

        return $active->reject(fn (Location $location) => $kept->contains('id', $location->id))->values();
    }
}
