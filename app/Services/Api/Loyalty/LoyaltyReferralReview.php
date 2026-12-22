<?php

namespace App\Services\Api\Loyalty;

use App\Models\User\LoyaltyReferral;
use App\Models\User\LoyaltyReferralProgramme;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\LoyaltyReferralRepository;
use App\Services\Shared\BusinessCalendar;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Doc 21 Phase H3c: a referral looked at (21.28) - with View Loyalty, what it
 * waits for, why it is held, and what each side is to be given or was; and,
 * under Manage Referrals, one held approved - its rewards given - or one not
 * settled yet ruled out, saying why.
 */
class LoyaltyReferralReview
{
    public function __construct(
        protected LoyaltyReferralRepository $referrals,
        protected LoyaltyReferralSettlement $settlement,
        protected LoyaltyReferralGiving $giving,
        protected LoyaltyReferralRewards $rewards,
        protected BusinessCalendar $calendar,
    ) {}

    /** Referral $id - while it is not settled, with what each side is to be given, in words, and what stands in its way today once it is held. */
    public function find(Workspace $workspace, int $id): LoyaltyReferral
    {
        $referral = $this->referrals->findFor($workspace, $id) ?? abort(404, 'Referral not found.');
        $today    = $this->calendar->today($workspace)->toDateString();

        foreach (LoyaltyReferralProgramme::SIDES as $side) {
            $referral->sides[$side] = [
                'promised' => $referral->isOpen() ? $this->rewards->words($workspace, $referral->programme, $side) : null,
                'obstacle' => $referral->status === LoyaltyReferral::QUALIFIED ? $this->giving->obstacle($workspace, $referral, $side, $today) : null,
            ];
        }

        return $referral;
    }

    /** Referral $id, held for review, approved: its rewards given now - a side that still cannot be given its own left out. */
    public function approve(Workspace $workspace, User $user, int $id): LoyaltyReferral
    {
        return $this->change($workspace, $id, function (LoyaltyReferral $referral) use ($workspace, $user) {
            if ($referral->status !== LoyaltyReferral::QUALIFIED) {
                $this->refuse('Only a referral held for review is approved.');
            }

            if ($failing = $this->settlement->failing($workspace, $referral)) {
                $this->refuse("{$failing} Rule it out instead.");
            }

            if ($referral->paid_on === null) {
                $this->refuse('Its purchase is no longer paid in full: approve it once it is.');
            }

            $today     = $this->calendar->today($workspace)->toDateString();
            $sides     = array_filter(LoyaltyReferralProgramme::SIDES, fn (string $side) => $this->giving->gives($referral, $side));
            $obstacles = array_filter(array_map(fn (string $side) => $this->giving->obstacle($workspace, $referral, $side, $today), $sides));

            // Nothing could be given: approved, it would be settled for good with no reward.
            if (count($obstacles) === count($sides)) {
                $this->refuse(implode(' ', array_unique($obstacles)).' Put it right first, or rule the referral out.');
            }

            $this->settlement->reward($workspace, $referral, $today, LoyaltyReferral::SOURCE_API, $user);
        });
    }

    /** Referral $id, not settled yet, ruled out for $reason: no one is given anything for it. */
    public function ruleOut(Workspace $workspace, User $user, int $id, string $reason): LoyaltyReferral
    {
        return $this->change($workspace, $id, function (LoyaltyReferral $referral) use ($user, $reason) {
            if (! $referral->isOpen()) {
                $this->refuse($referral->status === LoyaltyReferral::REWARDED ? 'It is rewarded already.' : 'It is ruled out already.');
            }

            $this->settlement->ruleOut($referral, trim($reason), LoyaltyReferral::SOURCE_API, $user);
        });
    }

    /** $workspace's referral $id changed by $apply, held with its sale until it is saved - and read again. */
    private function change(Workspace $workspace, int $id, callable $apply): LoyaltyReferral
    {
        $found = $this->referrals->findFor($workspace, $id) ?? abort(404, 'Referral not found.');

        DB::transaction(fn () => $apply($this->referrals->lockedWithSale($found->id)));

        return $this->find($workspace, $id);
    }

    private function refuse(string $why): never
    {
        throw ValidationException::withMessages(['status' => $why]);
    }
}
