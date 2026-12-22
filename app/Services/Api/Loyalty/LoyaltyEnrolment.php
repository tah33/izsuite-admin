<?php

namespace App\Services\Api\Loyalty;

use App\Models\User\Contact;
use App\Models\User\LoyaltyEarningRule;
use App\Models\User\LoyaltyMembership;
use App\Models\User\LoyaltyPointEntry;
use App\Models\User\LoyaltyProgramme;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerGroupRepository;
use App\Repositories\User\LoyaltyMembershipRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\User\Workspaces\WorkspaceSequence;

/**
 * Doc 21 Phase H3c: a customer made a member of a loyalty programme (21.21)
 * - by the business (LoyaltyMemberService), or to be given a referral's
 * bonus points (LoyaltyReferralGiving) - with their number, the points for
 * joining while it issues points, and at once a tier they qualify for. An
 * active customer, in one of its groups where it has some.
 */
class LoyaltyEnrolment
{
    public function __construct(
        protected LoyaltyMembershipRepository $memberships,
        protected CustomerGroupRepository $groups,
        protected LoyaltyLedger $ledger,
        protected WorkspaceSequence $sequence,
        protected LoyaltyTierReview $tierReview,
    ) {}

    /** Why $contact may not join $programme - null when they may. */
    public function refusal(Workspace $workspace, LoyaltyProgramme $programme, Contact $contact): ?string
    {
        if ($contact->role === Contact::ROLE_SUPPLIER) {
            return "{$contact->name} is a supplier: choose a customer.";
        }

        if (! $contact->is_active || $contact->merged_into_id !== null) {
            return "{$contact->name} is deactivated: choose an active customer.";
        }

        if ($programme->all_customers) {
            return null;
        }

        $theirs = $this->groups->ofContact($workspace, $contact->id)->pluck('id')->all();

        return array_intersect($theirs, $programme->groups->pluck('id')->all())
            ? null
            : "{$programme->name} is for ".$programme->groups->sortBy('name')->pluck('name')->join(', ', ' and ')." - add {$contact->name} to one of them first.";
    }

    /**
     * $contact a member of $programme - as it is now, held - from $today,
     * inside the caller's transaction: with its joining points while it issues
     * points, logged, and moved up at once to a tier they qualify for. By
     * $userId - no one, for a referral's reward - through $source.
     */
    public function join(Workspace $workspace, LoyaltyProgramme $programme, Contact $contact, string $today, ?int $userId, string $source): LoyaltyMembership
    {
        $membership = $this->memberships->create([
            'workspace_id' => $workspace->id,
            'programme_id' => $programme->id,
            'contact_id'   => $contact->id,
            'number'       => LoyaltyMembership::NUMBER_PREFIX.sprintf('%05d', $this->sequence->next($workspace->id, LoyaltyMembership::NUMBER_SEQUENCE)),
            'joined_on'    => $today,
            'created_by'   => $userId,
            'updated_by'   => $userId,
        ]);

        $joining = $programme->ruleOf(LoyaltyEarningRule::JOINING);

        // Paused meanwhile, it gives none.
        if ($joining && $programme->issuesOn($today)) {
            $this->ledger->post($membership, $today, [
                'type'       => LoyaltyPointEntry::EARNED,
                'rule'       => LoyaltyEarningRule::JOINING,
                'points'     => $joining->points,
                'expires_on' => $this->ledger->expiryFrom($today, $programme->expiry_months),
                'user_id'    => $userId,
                'source'     => $source,
            ]);
        }

        $earned = $membership->available_points > 0 ? ", with {$membership->available_points} {$programme->points_name} for joining" : '';

        ActivityLogService::record('created', "Added {$contact->name} to loyalty programme {$programme->name}, as member {$membership->number}{$earned}", $membership, ['source' => $source]);

        $this->tierReview->upgradeNow($workspace, $membership, $today);

        return $membership;
    }
}
