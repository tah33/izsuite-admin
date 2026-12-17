<?php

namespace App\Services\Api\Loyalty;

use App\Models\User\LoyaltyTierChange;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\LoyaltyTierRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Doc 21 Phase F3a: a loyalty member's tier, on their page - its changes,
 * the latest first, under View Loyalty; set by a user with a reason under
 * Manage Loyalty Members - approved custom criteria among them - and kept
 * until a user changes it or they qualify for a higher tier.
 */
class LoyaltyMemberTierService
{
    public function __construct(
        protected LoyaltyMemberService $members,
        protected LoyaltyTierRepository $tiers,
        protected LoyaltyTierReview $review,
        protected BusinessCalendar $calendar,
    ) {}

    /** A page of membership $id's tier changes, the latest first. */
    public function changes(Workspace $workspace, int $id, int $page): LengthAwarePaginator
    {
        return $this->tiers->changes($this->members->find($workspace, $id), $page);
    }

    /** Membership $id set to tier $tierId - an active tier of its programme - by $user, with $reason; not once closed. */
    public function set(Workspace $workspace, User $user, int $id, int $tierId, string $reason): array
    {
        $membership = $this->members->find($workspace, $id);

        DB::transaction(function () use ($workspace, $user, $membership, $tierId, $reason) {
            $current = $this->tiers->lockedForReview($membership->id);

            if ($current === null || $current->isClosed()) {
                throw ValidationException::withMessages(['tier_id' => 'The membership is closed: it is kept as it was.']);
            }

            $tier = $current->programme->tiers->firstWhere('id', $tierId);

            if ($tier === null || ! $tier->isActive()) {
                throw ValidationException::withMessages(['tier_id' => "Choose one of its programme's active tiers."]);
            }

            if ($current->tier_id === $tier->id && $current->tier_by_hand) {
                throw ValidationException::withMessages(['tier_id' => "They are {$tier->name} already, as set by hand."]);
            }

            $today = $this->calendar->today($workspace)->toDateString();

            // Its tier already, by measure: kept from now on by hand.
            if (! $this->review->move($workspace, $current, $tier, null, $today, LoyaltyTierChange::SOURCE_API, trim($reason), $user, true)) {
                ActivityLogService::record('updated', "Kept {$current->contact?->name} in tier {$tier->name} of loyalty programme {$current->programme->name} by hand: ".trim($reason), $current, ['source' => 'api']);
            }
        });

        return $this->members->details($workspace, $membership->id);
    }
}
