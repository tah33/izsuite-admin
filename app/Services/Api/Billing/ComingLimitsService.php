<?php

namespace App\Services\Api\Billing;

use App\Models\Billing\Package;
use App\Models\Billing\WorkspaceSubscription;
use App\Models\User\Location;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use App\Repositories\Billing\PackageRepository;
use App\Repositories\Billing\WorkspaceSubscriptionRepository;
use App\Repositories\User\WorkspaceRepository;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Shared\ActivityLogService;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Who and what stays active, chosen before a move to a lower plan happens
 * (Doc 12 section 25). While a move down - or a cancellation, to Billing
 * Starter - waits for the end of the paid period and the business has more
 * users or locations than the plan it moves to, its Business Owner can choose
 * those that stay (OverLimitChoice); the others are switched off as the plan
 * moves.
 *
 * The choice can be made again until then, and goes when the move changes or
 * is undone (WorkspaceSubscriptionRepository::save). Not made, or no longer
 * enough because more were added since, the owner chooses after the move, as
 * OverLimitService asks.
 */
class ComingLimitsService
{
    use RefusesConflicts;

    public function __construct(
        protected OverLimitChoice $choice,
        protected PackageRepository $packages,
        protected WorkspaceRepository $workspaceRepository,
        protected WorkspaceSubscriptionRepository $subscriptions,
    ) {}

    /**
     * For the subscription page: the plan $subscription moves to and when,
     * each of its limits the business is over, used of the limit; what
     * becomes of those chosen to go, as a sentence, null before a choice;
     * whether this user chooses, and whether what is chosen settles it. Null
     * while no move waits, or it stays within.
     *
     * @return array{package: string, on: CarbonInterface, users: ?array{used: int, limit: int}, locations: ?array{used: int, limit: int}, going: ?string, can_choose: bool, settled: bool}|null
     */
    public function overview(Workspace $workspace, User $user, ?WorkspaceSubscription $subscription): ?array
    {
        $to                  = $this->comingPlan($workspace, $subscription);
        $over                = $to ? $this->choice->over($workspace, $to) : null;

        if (! $over || (! $over['users'] && ! $over['locations'])) {
            return null;
        }

        [$leaving, $closing] = $this->going($workspace, $over, $subscription->off_at_move);

        $users               = $over['users'] ? ['used' => $over['users']['members']->count(), 'limit' => $over['users']['limit']] : null;
        $locations           = $over['locations'] ? ['used' => $over['locations']['locations']->count(), 'limit' => $over['locations']['limit']] : null;

        return [
            'package'    => $to->name,
            'on'         => $this->movesOn($subscription),
            'users'      => $users,
            'locations'  => $locations,
            'going'      => $this->choice->fate($leaving, $closing) ?: null,
            'can_choose' => $workspace->isOwnedBy($user),
            'settled'    => $this->fits($users, $leaving) && $this->fits($locations, $closing),
        ];
    }

    /**
     * What the coming plan leaves no room for, to choose from - and who and
     * what stays by the choice made already, null before one.
     *
     * @return array{package: string, users: ?array, locations: ?array, chosen: ?array{member_ids: list<int>, location_ids: list<int>}}
     */
    public function choices(Workspace $workspace, User $actor): array
    {
        [$subscription, $to] = $this->waiting($workspace, $actor);
        $over                = $this->choice->over($workspace, $to);
        [$leaving, $closing] = $this->going($workspace, $over, $subscription->off_at_move);

        return ['package' => $to->name, ...$over, 'chosen' => $subscription->off_at_move === null ? null : [
            'member_ids'   => $this->others($workspace, $over['users']['members'] ?? collect())->diff($leaving)->pluck('id')->values()->all(),
            'location_ids' => $this->besidesPrimary($over['locations']['locations'] ?? collect())->diff($closing)->pluck('id')->values()->all(),
        ]];
    }

    /** Keeps the choice for the move: $memberIds and $locationIds stay, with the owner and the Primary. Answers with what happens then, as a sentence. */
    public function choose(Workspace $workspace, User $actor, array $memberIds, array $locationIds): string
    {
        [$subscription, $to] = $this->waiting($workspace, $actor);
        $over                = $this->choice->over($workspace, $to);

        if (! $over['users'] && ! $over['locations']) {
            $this->refuse("Your business is within {$to->name}'s limits, so there is nothing to choose.");
        }

        [$leaving, $closing] = $this->choice->off($workspace, $over, $memberIds, $locationIds, $to->name);

        $this->subscriptions->save($workspace, ['off_at_move' => ['member_ids' => $leaving->pluck('id')->all(), 'location_ids' => $closing->pluck('id')->all()]]);

        $on                  = $this->movesOn($subscription)->format('j M Y');
        $fate                = $this->choice->fate($leaving, $closing);

        ActivityLogService::record('updated', "Chose what stays active when the plan moves to {$to->name} on {$on}: {$fate}", $workspace, ['source' => 'api']);

        return "Your choice is saved. When your plan moves to {$to->name} on {$on}, {$fate}. You can change this until then.";
    }

    /**
     * The plan has moved: those the owner chose are switched off - as far as
     * the business is over the plan it is on now, and never whoever owns it
     * by now, nor its Primary Location. The move stands whatever happens
     * here; what cannot be switched off is left for the owner to choose.
     *
     * @param  array{member_ids: list<int>, location_ids: list<int>}|null  $chosen
     */
    public function carryOut(Workspace $workspace, ?array $chosen): void
    {
        if ($chosen === null) {
            return;
        }

        try {
            $workspace           = $workspace->fresh();
            [$leaving, $closing] = $this->going($workspace, $this->choice->over($workspace, $this->workspaceRepository->termsOf($workspace)), $chosen);

            if ($leaving->isEmpty() && $closing->isEmpty()) {
                return;
            }

            $done                = $this->choice->switchOff($workspace, $workspace->user, $leaving, $closing);

            ActivityLogService::record('updated', "Kept the business within {$this->workspaceRepository->packageOf($workspace)?->name}, as its owner chose before the move: {$done}", $workspace, ['source' => 'system']);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** The plan the business moves to as its paid period ends: the lower one chosen, or Billing Starter once cancelled - null while it stays on its own. */
    private function comingPlan(Workspace $workspace, ?WorkspaceSubscription $subscription): ?Package
    {
        if ($subscription?->status !== WorkspaceSubscription::ACTIVE) {
            return null;
        }

        $to = $subscription->cancels_at_period_end ? $this->packages->starter() : $subscription->scheduledPackage;

        // Yearly to monthly is a move too, within the same limits.
        return $to && $to->id !== $workspace->package_id ? $to : null;
    }

    /** @return array{0: WorkspaceSubscription, 1: Package} the subscription with a move waiting, and the plan it moves to - for the owner alone */
    private function waiting(Workspace $workspace, User $actor): array
    {
        abort_unless($workspace->isOwnedBy($actor), 403, 'Only the Business Owner chooses what stays active.');

        $subscription = $this->subscriptions->for($workspace);
        $to           = $this->comingPlan($workspace, $subscription);

        if (! $to) {
            $this->refuse('Your business is not moving to another plan, so there is nothing to choose.');
        }

        return [$subscription, $to];
    }

    private function movesOn(WorkspaceSubscription $subscription): CarbonInterface
    {
        return $subscription->period_ends_on->copy()->addDay();
    }

    /**
     * Those $chosen to go among what is $over: never the owner or the
     * Primary, whoever and whichever they are by now.
     *
     * @return array{0: Collection<int, WorkspaceMember>, 1: Collection<int, Location>}
     */
    private function going(Workspace $workspace, array $over, ?array $chosen): array
    {
        return [
            $this->others($workspace, $over['users']['members'] ?? collect())->whereIn('id', $chosen['member_ids'] ?? [])->values(),
            $this->besidesPrimary($over['locations']['locations'] ?? collect())->whereIn('id', $chosen['location_ids'] ?? [])->values(),
        ];
    }

    /** Whether $count comes within its limit once $going have gone; one not passed is within it anyway. */
    private function fits(?array $count, Collection $going): bool
    {
        return $count === null || $count['used'] - $going->count() <= $count['limit'];
    }

    private function others(Workspace $workspace, Collection $members): Collection
    {
        return $members->reject(fn (WorkspaceMember $member) => $member->isOwnerOf($workspace));
    }

    private function besidesPrimary(Collection $locations): Collection
    {
        return $locations->reject(fn (Location $location) => $location->is_primary);
    }
}
