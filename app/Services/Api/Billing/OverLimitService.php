<?php

namespace App\Services\Api\Billing;

use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\WorkspaceRepository;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Shared\ActivityLogService;
use App\Services\User\Workspaces\PlanLimits;
use Illuminate\Support\Collection;

/**
 * A business over its plan's user or location limit - after a move to a
 * lower plan - brought back within it (Doc 13 section 14): its Business
 * Owner chooses the users and the locations that stay active
 * (OverLimitChoice). The other users are suspended and their pending
 * invitations withdrawn; the other locations become inactive. Nothing is
 * deleted: a suspended user can be reactivated, and a location turned on
 * again, once the plan has room, and an inactive location's records stay
 * readable.
 *
 * Until the owner chooses, nothing is switched off; only adding more is
 * refused (PlanLimits). They can also choose before the move
 * (ComingLimitsService).
 */
class OverLimitService
{
    use RefusesConflicts;

    public function __construct(
        protected OverLimitChoice $choice,
        protected PlanLimits $planLimits,
        protected WorkspaceRepository $workspaceRepository,
    ) {}

    /**
     * What is over a limit of its plan, to choose from; a limit not passed
     * comes as null.
     *
     * @return array{package: ?string, users: ?array{limit: int, members: Collection}, locations: ?array{limit: int, locations: Collection}}
     */
    public function choices(Workspace $workspace, User $actor): array
    {
        abort_unless($workspace->isOwnedBy($actor), 403, 'Only the Business Owner chooses what stays active.');

        return [
            'package' => $this->workspaceRepository->packageOf($workspace)?->name,
            ...$this->choice->over($workspace, $this->workspaceRepository->termsOf($workspace)),
        ];
    }

    /**
     * Keeps the owner and $memberIds, the Primary and $locationIds, active;
     * suspends the other users, withdraws the other invitations and turns the
     * other locations off, the whole in one entry of the log besides their
     * own. Answers with what was done, as a sentence, and the business's
     * usage now.
     *
     * @return array{message: string, usage: array}
     */
    public function keep(Workspace $workspace, User $actor, array $memberIds, array $locationIds): array
    {
        $choices             = $this->choices($workspace, $actor);

        if (! $choices['users'] && ! $choices['locations']) {
            $this->refuse('Your business is within its plan\'s limits, so there is nothing to choose.');
        }

        [$leaving, $closing] = $this->choice->off($workspace, $choices, $memberIds, $locationIds, 'Your plan');
        $done                = $this->choice->switchOff($workspace, $actor, $leaving, $closing);
        $sentence            = "Kept the business within {$choices['package']}".($done ? ": {$done}" : '');

        ActivityLogService::record('updated', $sentence, $workspace, ['source' => 'api']);

        return ['message' => "{$sentence}.", 'usage' => $this->planLimits->usage($workspace)];
    }
}
