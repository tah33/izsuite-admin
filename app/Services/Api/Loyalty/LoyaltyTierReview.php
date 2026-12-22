<?php

namespace App\Services\Api\Loyalty;

use App\Mail\RecordMail;
use App\Models\User\LoyaltyMembership;
use App\Models\User\LoyaltyProgramme;
use App\Models\User\LoyaltyTier;
use App\Models\User\LoyaltyTierChange;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\EmailSettingRepository;
use App\Repositories\User\LoyaltyTierRepository;
use App\Services\Api\Documents\EmailSettingService;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Services\User\Apps\WorkspaceApps;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Doc 21 Phase F3a: loyalty members' tiers reviewed (21.25). A member holds
 * the highest active tier they qualify for - by their eligible spending,
 * points earned or purchases over its period, or their subscriptions
 * running. They reach it as soon as they qualify - when a sale's points are
 * made available, on joining, at the daily review - or, for a tier reached
 * monthly, at the month's first review. Once they no longer qualify, the
 * daily review moves them down to the highest tier below it they qualify
 * for, after their tier's grace - never from one kept for good. A tier a
 * user set is kept until a user changes it or they qualify for a higher
 * one. An inactive tier is left at the next review, whoever set it.
 *
 * Each move is recorded, logged and - where its programme says so - told to
 * the customer by e-mail once it is saved; journeys take it from the record.
 * While Loyalty is off, no one moves.
 */
class LoyaltyTierReview
{
    /** The most members of a business one run reviews. */
    public const PER_RUN = 2000;

    public function __construct(
        protected LoyaltyTierRepository $tiers,
        protected BusinessCalendar $calendar,
        protected EmailSettingRepository $emailSettings,
        protected EmailSettingService $emailSettingService,
    ) {}

    /** The scheduler's: each business's members due their review - once a day, in its today. Returns how many moved. */
    public function reviewDue(): int
    {
        $moved = 0;

        foreach ($this->tiers->workspacesWithTiers() as $workspace) {
            if (! $this->loyaltyOn($workspace)) {
                continue;
            }

            $today = $this->calendar->today($workspace)->toDateString();

            foreach ($this->tiers->dueForReview($workspace->id, $today, self::PER_RUN) as $due) {
                $moved += DB::transaction(function () use ($workspace, $due, $today) {
                    $membership = $this->tiers->lockedForReview($due->id);

                    if ($membership === null || $membership->status !== LoyaltyMembership::ACTIVE) {
                        return 0;
                    }

                    $didMove = $this->review($workspace, $membership, $today, true);
                    $this->tiers->updateMembership($membership, ['tier_reviewed_on' => $today]);

                    return $didMove ? 1 : 0;
                });
            }
        }

        return $moved;
    }

    /** Inside the transaction that gave $membership points or made it a member: moved up at once to a higher tier it now qualifies for, where that tier is reached at once. */
    public function upgradeNow(Workspace $workspace, LoyaltyMembership $membership, string $today): void
    {
        if (! $this->loyaltyOn($workspace)) {
            return;
        }

        $current = $this->tiers->lockedForReview($membership->id);

        if ($current !== null && $current->status === LoyaltyMembership::ACTIVE && $current->programme->tiers->isNotEmpty()
            && in_array($current->programme->status, [LoyaltyProgramme::ACTIVE, LoyaltyProgramme::PAUSED], true)) {
            $this->review($workspace, $current, $today, false);
        }
    }

    /**
     * $membership (locked, with its programme's tiers, its tier and its
     * customer) moved to $tier - none, for none - on $today, by $source:
     * recorded with why, logged, and told to its customer where its
     * programme says so - not with $tell false. Returns whether it moved.
     */
    public function move(Workspace $workspace, LoyaltyMembership $membership, ?LoyaltyTier $tier, ?string $measured, string $today, string $source, string $reason, ?User $user = null, bool $byHand = false, bool $tell = true): bool
    {
        $from = $membership->tier;

        if ($from?->id === $tier?->id) {
            $this->tiers->updateMembership($membership, ['tier_by_hand' => $byHand && $tier !== null, 'tier_grace_until' => null]);

            return false;
        }

        $up = $tier !== null && ($from === null || $tier->level > $from->level);

        $this->tiers->updateMembership($membership, [
            'tier_id'          => $tier?->id,
            'tier_since'       => $tier ? $today : null,
            'tier_grace_until' => null,
            'tier_by_hand'     => $byHand && $tier !== null,
        ]);
        $this->tiers->recordChange([
            'workspace_id'  => $membership->workspace_id,
            'membership_id' => $membership->id,
            'programme_id'  => $membership->programme_id,
            'contact_id'    => $membership->contact_id,
            'from_tier_id'  => $from?->id,
            'to_tier_id'    => $tier?->id,
            'direction'     => $up ? LoyaltyTierChange::UP : LoyaltyTierChange::DOWN,
            'measured'      => $measured,
            'reason'        => mb_substr($reason, 0, 500),
            'occurred_on'   => $today,
            'user_id'       => $user?->id,
            'source'        => $source,
        ]);
        $membership->setRelation('tier', $tier);

        $name = $membership->contact?->name ?? "member {$membership->number}";
        $what = $tier ? ($up ? "Moved {$name} up to tier {$tier->name}" : "Moved {$name} down to tier {$tier->name}") : "Took {$name} out of tier {$from->name}";

        ActivityLogService::record('updated', "{$what} of loyalty programme {$membership->programme->name}: {$reason}", $membership, ['source' => $source]);

        if ($tell && $tier !== null && $membership->programme->notify_tier_changes) {
            $this->tell($workspace, $membership, $tier, $up);
        }

        return true;
    }

    /** What $membership measures for $tier's basis on $today, over its period: an amount, points, purchases or subscriptions. */
    public function measure(LoyaltyMembership $membership, LoyaltyTier $tier, string $today): string
    {
        $from = $tier->period_months ? CarbonImmutable::parse($today)->subMonthsNoOverflow($tier->period_months)->addDay()->toDateString() : null;

        return match ($tier->basis) {
            LoyaltyTier::SPENDING     => $this->tiers->salesOf($membership, $from)[0],
            LoyaltyTier::PURCHASES    => (string) $this->tiers->salesOf($membership, $from)[1],
            LoyaltyTier::POINTS       => (string) $this->tiers->pointsEarned($membership, $from),
            LoyaltyTier::SUBSCRIPTION => (string) $this->tiers->subscriptionsRunning($membership->workspace_id, $membership->contact_id),
            default                   => '0',
        };
    }

    /**
     * $membership reviewed on $today - at the daily review, or at once:
     * moved up to the highest active tier it qualifies for that it may reach
     * now; at the daily review, moved down once it no longer qualifies for
     * its tier, after the grace. Returns whether it moved.
     */
    private function review(Workspace $workspace, LoyaltyMembership $membership, string $today, bool $daily): bool
    {
        $current = $membership->tier;
        $source  = $daily ? LoyaltyTierChange::SOURCE_SCHEDULER : LoyaltyTierChange::SOURCE_SYSTEM;
        $month   = $daily && ($membership->tier_reviewed_on === null || $membership->tier_reviewed_on->format('Y-m') < substr($today, 0, 7));
        $found   = [];
        $measure = function (LoyaltyTier $tier) use ($membership, $today, &$found) {
            return $found["{$tier->basis}:{$tier->period_months}"] ??= $this->measure($membership, $tier, $today);
        };

        $qualified = $membership->programme->tiers
            ->filter(fn (LoyaltyTier $tier) => $tier->isActive() && $tier->isMeasured() && bccomp($measure($tier), (string) $tier->threshold, 2) >= 0)
            ->sortByDesc('level');
        $top = $qualified->first();
        $up  = $qualified->first(fn (LoyaltyTier $tier) => $tier->upgrade === LoyaltyTier::AT_ONCE || $month);

        if ($up !== null && ($current === null || $up->level > $current->level)) {
            return $this->move($workspace, $membership, $up, $measure($up), $today, $source, $this->qualifiedBy($workspace, $membership, $up, $measure($up)));
        }

        if ($current === null) {
            return false;
        }

        // A user's choice - or approval - holds until a user changes it or a higher tier is reached, while its tier is active.
        if ($current->isActive() && ($membership->tier_by_hand || ! $current->isMeasured())) {
            return false;
        }

        if ($current->isActive() && $top !== null && $top->level >= $current->level) {
            if ($membership->tier_grace_until !== null) {
                $this->tiers->updateMembership($membership, ['tier_grace_until' => null]);
            }

            return false;
        }

        if (! $daily) {
            return false;
        }

        // No longer qualifying: kept for good, kept; else left once its grace has passed - an inactive tier at once.
        if ($current->isActive()) {
            if ($current->downgrade === LoyaltyTier::NEVER) {
                return false;
            }

            if ($membership->tier_grace_until === null && $current->grace_days > 0) {
                $this->tiers->updateMembership($membership, ['tier_grace_until' => CarbonImmutable::parse($today)->addDays($current->grace_days)->toDateString()]);

                return false;
            }

            if ($membership->tier_grace_until !== null && $membership->tier_grace_until->toDateString() >= $today) {
                return false;
            }
        }

        // To the highest tier below it they qualify for - none, for none.
        $down     = $qualified->first(fn (LoyaltyTier $tier) => $tier->level < $current->level);
        $reason   = $current->isActive() ? 'No longer qualifies for '.$current->name : $current->name.' was made inactive';
        $measured = $down ? $measure($down) : ($current->isMeasured() ? $measure($current) : null);

        return $this->move($workspace, $membership, $down, $measured, $today, $source, $down ? "{$reason}; ".lcfirst($this->qualifiedBy($workspace, $membership, $down, $measured)) : $reason);
    }

    /** Why $membership qualifies for $tier, as $measured: "Spent USD 1,520.00 in the last 12 months". */
    private function qualifiedBy(Workspace $workspace, LoyaltyMembership $membership, LoyaltyTier $tier, string $measured): string
    {
        $over = $tier->period_months ? ' in the last '.($tier->period_months === 1 ? 'month' : "{$tier->period_months} months") : ' since joining';
        $many = (int) $measured;

        return match ($tier->basis) {
            LoyaltyTier::SPENDING     => "Spent {$workspace->base_currency} ".number_format((float) $measured, 2).$over,
            LoyaltyTier::POINTS       => 'Earned '.number_format($many)." {$membership->programme->points_name}{$over}",
            LoyaltyTier::PURCHASES    => 'Made '.number_format($many).($many === 1 ? ' purchase' : ' purchases').$over,
            LoyaltyTier::SUBSCRIPTION => "Keeps {$many} ".($many === 1 ? 'subscription' : 'subscriptions').' running',
            default                   => 'Approved',
        };
    }

    /** $membership's customer told by e-mail, once its move is saved, of their new tier - none without an e-mail address. */
    private function tell(Workspace $workspace, LoyaltyMembership $membership, LoyaltyTier $tier, bool $up): void
    {
        $email = $membership->contact?->email;

        if (blank($email)) {
            return;
        }

        $programme = $membership->programme;
        $subject   = $up ? "You are now {$tier->name} in {$programme->name}" : "Your tier in {$programme->name} is now {$tier->name}";
        $lines     = [
            "Dear {$membership->contact->name},",
            '',
            ($up ? "You have reached {$tier->name} in {$programme->name}" : "Your tier in {$programme->name} is now {$tier->name}").", as member {$membership->number}.",
        ];

        if (bccomp((string) $tier->multiplier, '1', 2) > 0) {
            $lines[] = 'Your purchases now earn '.rtrim(rtrim((string) $tier->multiplier, '0'), '.')." times the {$programme->points_name}.";
        }

        if (filled($tier->benefits)) {
            array_push($lines, '', $tier->benefits);
        }

        DB::afterCommit(function () use ($workspace, $email, $subject, $lines) {
            try {
                $setting = $this->emailSettings->forWorkspace($workspace);
                $sender  = $this->emailSettingService->senderName($workspace, $setting);

                Mail::to($email)->queue(new RecordMail($subject, implode("\n", [...$lines, '', $sender]), $sender, $this->emailSettingService->replyTo($workspace, $setting), []));
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    private function loyaltyOn(Workspace $workspace): bool
    {
        return WorkspaceApps::for($workspace)->has('loyalty');
    }
}
