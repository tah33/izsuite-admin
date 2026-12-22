<?php

namespace App\Services\Api\Loyalty;

use App\Models\User\Contact;
use App\Models\User\LoyaltyMembership;
use App\Models\User\LoyaltyTierChange;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\LoyaltyMembershipRepository;
use App\Repositories\User\LoyaltyMergeRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;

/**
 * Doc 21 Phase J5b (21.38): Loyalty's records of a contact merged into
 * another (ContactMergeService), inside the transaction merging them. They
 * become the kept one's - whether Loyalty is on or off, as nothing is earned
 * or used by it.
 *
 * Both members of one programme, the kept one's membership stands. The
 * other's points move to it by an entry in each ledger, neither written
 * again, with their days to expire and the rewards redeemed for some; it is
 * closed and names the one it was merged into, where its sales - paid,
 * credited or voided from then on - move their points. The one that stands
 * has the higher tier of the two, and is suspended where either was.
 *
 * With a referral code each, both go on: a friend who gives the merged
 * one's is the kept one's (LoyaltyReferralCodeRepository::findByCode()).
 */
class LoyaltyMerge
{
    public function __construct(
        protected LoyaltyMembershipRepository $memberships,
        protected LoyaltyMergeRepository $records,
        protected LoyaltyLedger $ledger,
        protected LoyaltyTierReview $tierReview,
        protected BusinessCalendar $calendar,
    ) {}

    /** @return array<string, int> How many of $from's records would move. */
    public function moving(Contact $from): array
    {
        return $this->records->moving($from);
    }

    /** $from's records $to's, by $user. */
    public function move(Workspace $workspace, User $user, Contact $from, Contact $to): void
    {
        $open  = fn (Contact $contact) => $this->memberships->heldOf($contact->id)->reject(fn (LoyaltyMembership $membership) => $membership->isClosed())->keyBy('programme_id');
        $kept  = $open($to);
        $today = $this->calendar->today($workspace)->toDateString();

        foreach ($open($from)->intersectByKeys($kept) as $programmeId => $membership) {
            $this->join($workspace, $user, $membership, $kept->get($programmeId), $today);
        }

        $this->records->move($from, $to);
    }

    /** Membership $from merged into $to, both of one programme, both held. */
    private function join(Workspace $workspace, User $user, LoyaltyMembership $from, LoyaltyMembership $to, string $today): void
    {
        $points = $from->available_points + $from->pending_points;

        if ($from->status === LoyaltyMembership::SUSPENDED && $to->status === LoyaltyMembership::ACTIVE) {
            $this->memberships->update($to, ['status' => LoyaltyMembership::SUSPENDED, 'status_reason' => $from->status_reason, 'suspended_at' => $from->suspended_at]);
        }

        $this->ledger->merge($from, $to, $today, $user->id);
        $this->memberships->update($from, ['status' => LoyaltyMembership::CLOSED, 'status_reason' => "Merged into {$to->number}, as its customer was", 'closed_at' => now(), 'merged_into_id' => $to->id, 'updated_by' => $user->id]);
        $this->memberships->update($to, ['updated_by' => $user->id]);
        $this->records->follow($from, $to);

        ActivityLogService::record('updated', "Merged loyalty member {$from->number} into {$to->number}".($points > 0 ? ': '.number_format($points)." {$to->programme->points_name} moved" : ''), $to, ['source' => 'api'], $user);

        if ($from->tier !== null && ($to->tier === null || $from->tier->level > $to->tier->level)) {
            // They had it already: no one is told again.
            $this->tierReview->move($workspace, $to, $from->tier, null, $today, LoyaltyTierChange::SOURCE_API, "Member {$from->number}, merged into it, had it", $user, (bool) $from->tier_by_hand, false);
            $this->memberships->update($to, ['tier_since' => $from->tier_since]);
        }

        // The sales of the two together may reach a higher one.
        $this->tierReview->upgradeNow($workspace, $to, $today);
    }
}
