<?php

namespace App\Services\Api\Loyalty;

use App\Models\User\LoyaltyEarningRule;
use App\Models\User\LoyaltyMembership;
use App\Models\User\LoyaltyPointEntry;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\LoyaltyMembershipRepository;
use App\Repositories\User\LoyaltyPointRepository;
use App\Repositories\User\LoyaltyProgrammeRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Services\User\Apps\WorkspaceApps;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Doc 21 Phase F2a: a member's points moved (21.22, 21.23) - adjusted by
 * hand under Adjust Loyalty Points, with a reason, never below none; given
 * for birthdays, once a year in the birthday month while the programme
 * issues points; and expired on their day. The scheduler's runs go by each
 * business's own today. While Loyalty is off, no point moves (21.37).
 */
class LoyaltyPointService
{
    /** The most memberships one run looks at, per business or programme. */
    private const PER_RUN = 500;

    public function __construct(
        protected LoyaltyMemberService $members,
        protected LoyaltyMembershipRepository $memberships,
        protected LoyaltyPointRepository $points,
        protected LoyaltyProgrammeRepository $programmes,
        protected LoyaltyLedger $ledger,
        protected BusinessCalendar $calendar,
    ) {}

    /** Membership $id's points changed by $points - added, or taken away, never below none - for $reason. */
    public function adjust(Workspace $workspace, User $user, int $id, int $points, string $reason): array
    {
        $membership = $this->members->find($workspace, $id);

        DB::transaction(function () use ($workspace, $user, $membership, $points, $reason) {
            $current = $this->memberships->locked($membership);
            $name    = $current->programme->points_name;

            if ($current->isClosed()) {
                throw ValidationException::withMessages(['points' => 'It is closed: its points no longer change.']);
            }

            if ($current->available_points + $points < 0) {
                throw ValidationException::withMessages(['points' => "It has {$current->available_points} {$name} available: take away {$current->available_points} at most."]);
            }

            $today = $this->calendar->today($workspace)->toDateString();

            $this->ledger->post($current, $today, [
                'type'       => LoyaltyPointEntry::ADJUSTMENT,
                'points'     => $points,
                'expires_on' => $points > 0 ? $this->ledger->expiryFrom($today, $current->programme->expiry_months) : null,
                'reason'     => trim($reason),
                'user_id'    => $user->id,
                'source'     => LoyaltyPointEntry::SOURCE_API,
            ]);

            ActivityLogService::record('updated', "Adjusted loyalty member {$current->number}'s {$name} by ".sprintf('%+d', $points).': '.trim($reason), $current, ['source' => 'api']);
        });

        return $this->members->details($workspace, $id);
    }

    /** The scheduler's: the points whose day to expire has come, in each business's today, expire - lot by lot. Returns how many lots expired. */
    public function expireDue(): int
    {
        $expired = 0;

        // Two days ahead of UTC's today: no business's today is later.
        foreach ($this->points->workspacesExpiringBefore(CarbonImmutable::now('UTC')->addDays(2)->toDateString()) as $workspace) {
            if (! $this->loyaltyOn($workspace)) {
                continue;
            }

            $today = $this->calendar->today($workspace)->toDateString();

            foreach ($this->points->expiringIn($workspace->id, $today, self::PER_RUN) as $membership) {
                $expired += DB::transaction(function () use ($membership, $today) {
                    $current = $this->memberships->locked($membership);
                    $lots    = $this->points->lotsExpiring($current, $today);

                    foreach ($lots as $lot) {
                        $this->ledger->post($current, $today, ['type' => LoyaltyPointEntry::EXPIRED, 'points' => -$lot->remaining, 'source' => LoyaltyPointEntry::SOURCE_SCHEDULER], $lot);
                    }

                    return $lots->count();
                });
            }
        }

        return $expired;
    }

    /**
     * The scheduler's: each active member of a programme with a birthday
     * rule, issuing points today, given its points once a year - in their
     * birthday month, in the business's today. Returns how many were given.
     */
    public function giveBirthdayPoints(): int
    {
        $given = 0;

        foreach ($this->programmes->activeWithRule(LoyaltyEarningRule::BIRTHDAY) as $programme) {
            if (! $this->loyaltyOn($programme->workspace)) {
                continue;
            }

            $today = $this->calendar->today($programme->workspace);
            $day   = $today->toDateString();
            $since = $today->startOfYear()->toDateString();

            if (! $programme->issuesOn($day)) {
                continue;
            }

            foreach ($this->memberships->birthdaysDue($programme, $today->month, $since, self::PER_RUN) as $membership) {
                $given += DB::transaction(function () use ($programme, $membership, $day, $since) {
                    $current = $this->memberships->locked($membership);

                    if ($current?->status !== LoyaltyMembership::ACTIVE || $this->points->hasRuleSince($current, LoyaltyEarningRule::BIRTHDAY, $since)) {
                        return 0;
                    }

                    $this->ledger->post($current, $day, [
                        'type'       => LoyaltyPointEntry::EARNED,
                        'rule'       => LoyaltyEarningRule::BIRTHDAY,
                        'points'     => $programme->ruleOf(LoyaltyEarningRule::BIRTHDAY)->points,
                        'expires_on' => $this->ledger->expiryFrom($day, $programme->expiry_months),
                        'source'     => LoyaltyPointEntry::SOURCE_SCHEDULER,
                    ]);

                    return 1;
                });
            }
        }

        return $given;
    }

    /** Whether Loyalty is on for $workspace: while it is off, no point moves. */
    private function loyaltyOn(Workspace $workspace): bool
    {
        return WorkspaceApps::for($workspace)->has('loyalty');
    }
}
