<?php

namespace App\Services\Api\Loyalty;

use App\Models\User\LoyaltyCoupon;
use App\Models\User\LoyaltyMembership;
use App\Models\User\LoyaltyPointEntry;
use App\Models\User\LoyaltyProgramme;
use App\Models\User\LoyaltyReward;
use App\Models\User\LoyaltyRewardRedemption;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\LoyaltyCouponRepository;
use App\Repositories\User\LoyaltyMembershipRepository;
use App\Repositories\User\LoyaltyRewardRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Doc 21 Phase G4a: a member's rewards (21.24) - redeemed for them by whoever
 * may redeem points by hand: their points spent and the code issued - or the
 * benefit noted as given - in one transaction, the member locked, so a reward
 * refused spends nothing. Cancelled while its code is unused - before its
 * last day or after - its points are given back and its code disabled; a
 * code used on a sale is kept until the sale is voided.
 */
class LoyaltyMemberRewardService
{
    public function __construct(
        protected LoyaltyRewardRepository $rewards,
        protected LoyaltyMemberService $members,
        protected LoyaltyMembershipRepository $memberships,
        protected LoyaltyCouponRepository $coupons,
        protected LoyaltyCouponIssue $issue,
        protected LoyaltyLedger $ledger,
        protected BusinessCalendar $calendar,
    ) {}

    /** Member $id's rewards redeemed, the latest first. */
    public function list(Workspace $workspace, int $memberId, int $page): LengthAwarePaginator
    {
        return $this->rewards->redemptionsOf($this->members->find($workspace, $memberId), $page);
    }

    public function redeem(Workspace $workspace, User $user, int $memberId, int $rewardId): LoyaltyRewardRedemption
    {
        $membership = $this->members->find($workspace, $memberId);
        $reward     = $this->rewards->findFor($workspace, $rewardId);

        if (! $reward || $reward->programme_id !== $membership->programme_id) {
            throw ValidationException::withMessages(['reward_id' => "Choose one of its programme's rewards."]);
        }

        $id = DB::transaction(function () use ($workspace, $user, $membership, $reward) {
            $current   = $this->memberships->locked($membership);
            $programme = $current->programme;
            $name      = $programme->points_name;
            $refused   = match (true) {
                $programme->status !== LoyaltyProgramme::ACTIVE     => "{$programme->name} is not active: its points are not redeemed now.",
                $current->status === LoyaltyMembership::SUSPENDED   => 'This membership is suspended: reactivate it first.',
                $current->isClosed()                                => 'This membership is closed: its points are not redeemed.',
                $reward->status !== LoyaltyReward::ACTIVE           => "{$reward->name} is not offered now: make it active first.",
                $current->available_points < $reward->points        => $current->contact->name.' has '.number_format($current->available_points)." {$name} available: {$reward->name} takes ".number_format($reward->points).'.',
                default                                             => null,
            };

            if ($refused) {
                throw ValidationException::withMessages(['reward_id' => $refused]);
            }

            $today  = $this->calendar->today($workspace)->toDateString();
            $coupon = $reward->isCoded() ? $this->issue->issue($workspace, $current->contact_id, [
                'name'           => $reward->name,
                'discount_type'  => $reward->kind,
                'discount_value' => $reward->value,
                'max_discount'   => $reward->max_discount,
                'minimum'        => $reward->minimum,
                'item_id'        => $reward->item_id,
            ], LoyaltyRewardService::codeChannels($programme), $today, $reward->valid_days, $user->id) : null;

            $this->ledger->post($current, $today, [
                'type'    => LoyaltyPointEntry::REDEEMED,
                'points'  => -$reward->points,
                'reason'  => "Redeemed for reward {$reward->name}",
                'user_id' => $user->id,
                'source'  => LoyaltyPointEntry::SOURCE_API,
            ]);

            $redemption = $this->rewards->createRedemption([
                'workspace_id'  => $workspace->id,
                'reward_id'     => $reward->id,
                'membership_id' => $current->id,
                'coupon_id'     => $coupon?->id,
                'points'        => $reward->points,
                'status'        => $coupon ? LoyaltyRewardRedemption::ISSUED : LoyaltyRewardRedemption::GIVEN,
                'created_by'    => $user->id,
            ]);

            ActivityLogService::record('updated', 'Redeemed '.number_format($reward->points)." {$name} of loyalty member {$current->number} for reward {$reward->name}".($coupon ? ": code {$coupon->code}" : ''), $current, ['source' => 'api']);

            return $redemption->id;
        });

        return $this->rewards->redemption($id);
    }

    /** Member $memberId's reward $id cancelled: its points given back, its code disabled. */
    public function cancel(Workspace $workspace, User $user, int $memberId, int $id): LoyaltyRewardRedemption
    {
        $membership = $this->members->find($workspace, $memberId);

        if (! $this->rewards->findRedemption($membership, $id)) {
            abort(404, 'Reward redemption not found.');
        }

        DB::transaction(function () use ($workspace, $user, $membership, $id) {
            $current    = $this->memberships->locked($membership);
            $redemption = $this->rewards->findRedemption($current, $id, true);
            $coupon     = $redemption->coupon_id ? $this->coupons->findLocked($workspace, $redemption->coupon_id) : null;
            $refused    = match (true) {
                $redemption->status === LoyaltyRewardRedemption::CANCELLED => 'It is cancelled already.',
                $current->isClosed()                                       => 'This membership is closed: its points no longer change.',
                $coupon && $this->coupons->uses($coupon, null, true) > 0   => 'Its code was used on a sale: void the sale first, or keep it.',
                default                                                    => null,
            };

            if ($refused) {
                throw ValidationException::withMessages(['redemption' => $refused]);
            }

            $today = $this->calendar->today($workspace)->toDateString();
            $name  = $current->programme->points_name;

            $this->ledger->post($current, $today, [
                'type'       => LoyaltyPointEntry::REDEEMED,
                'points'     => $redemption->points,
                'expires_on' => $this->ledger->expiryFrom($today, $current->programme->expiry_months),
                'reason'     => "Given back: {$redemption->reward->name} cancelled",
                'user_id'    => $user->id,
                'source'     => LoyaltyPointEntry::SOURCE_API,
            ]);

            if ($coupon) {
                $this->coupons->update($coupon, ['status' => LoyaltyCoupon::DISABLED, 'updated_by' => $user->id]);
            }

            $this->rewards->updateRedemption($redemption, ['status' => LoyaltyRewardRedemption::CANCELLED, 'cancelled_by' => $user->id, 'cancelled_at' => now()]);

            ActivityLogService::record('updated', "Cancelled reward {$redemption->reward->name} of loyalty member {$current->number}: ".number_format($redemption->points)." {$name} given back", $current, ['source' => 'api']);
        });

        return $this->rewards->redemption($id);
    }
}
