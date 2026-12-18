<?php

namespace App\Services\Api\Loyalty;

use App\Models\User\LoyaltyMembership;
use App\Models\User\LoyaltyPointEntry;
use App\Models\User\LoyaltyPointLot;
use App\Repositories\User\LoyaltyMembershipRepository;
use App\Repositories\User\LoyaltyPointRepository;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * The loyalty point ledger (Doc 21 Phase F2a, 21.23): each movement of a
 * member's points written once, with the balances after it, and kept in the
 * membership's points. The points it makes available are a lot of their
 * own, with the day they expire; the points it takes leave the lots that
 * expire soonest - or, expiring, their own lot. A membership's available and
 * pending points never go below zero.
 *
 * Points are not money: they make no payment, receivable or account entry.
 * Its callers hold the membership locked, in a transaction.
 */
class LoyaltyLedger
{
    public function __construct(
        protected LoyaltyPointRepository $points,
        protected LoyaltyMembershipRepository $memberships,
    ) {}

    /**
     * Writes $movement for $membership on $day (Y-m-d, the business's): its
     * type; the points it adds to or takes from its available points, and
     * its pending ones; what earned them, the day the points it adds expire,
     * the sale it is for, its reason, and the user or the scheduler making
     * it. Taking $lot's points, it expires that lot.
     *
     * @param  array{type: string, points?: int, pending?: int, rule?: ?string, expires_on?: ?string, sales_document_id?: ?int, value?: ?string, reason?: ?string, user_id?: ?int, source: string}  $movement
     */
    public function post(LoyaltyMembership $membership, string $day, array $movement, ?LoyaltyPointLot $lot = null): LoyaltyPointEntry
    {
        $points  = (int) ($movement['points'] ?? 0);
        $pending = (int) ($movement['pending'] ?? 0);
        $balance = $membership->available_points + $points;
        $waiting = $membership->pending_points + $pending;

        if ($balance < 0 || $waiting < 0) {
            throw new LogicException("Loyalty membership {$membership->id} would have fewer than no points.");
        }

        $entry = $this->points->record([
            'workspace_id'      => $membership->workspace_id,
            'membership_id'     => $membership->id,
            'programme_id'      => $membership->programme_id,
            'contact_id'        => $membership->contact_id,
            'type'              => $movement['type'],
            'rule'              => $movement['rule'] ?? null,
            'points'            => $points,
            'pending'           => $pending,
            // A sale's pending points: what it was worth, in the base currency - its tiers' spending (Phase F3a).
            'value'             => $movement['value'] ?? null,
            'balance'           => $balance,
            'pending_balance'   => $waiting,
            'sales_document_id' => $movement['sales_document_id'] ?? null,
            // Doc 21 Phase G3e: an online order's, before its invoice.
            'ecommerce_order_id' => $movement['ecommerce_order_id'] ?? null,
            'occurred_on'       => $day,
            // What it adds expires on its day; an expiring lot's entry keeps the lot's.
            'expires_on'        => $points > 0 ? ($movement['expires_on'] ?? null) : $lot?->expires_on?->toDateString(),
            'reason'            => $movement['reason'] ?? null,
            'user_id'           => $movement['user_id'] ?? null,
            'source'            => $movement['source'],
        ]);

        if ($points > 0) {
            $this->points->addLot(['membership_id' => $membership->id, 'entry_id' => $entry->id, 'points' => $points, 'remaining' => $points, 'expires_on' => $movement['expires_on'] ?? null]);
        } elseif ($points < 0) {
            $lot ? $this->points->setRemaining($lot, $lot->remaining + $points) : $this->take($membership, -$points);
        }

        $this->memberships->update($membership, [
            'available_points' => $balance,
            'pending_points'   => $waiting,
            ...($movement['type'] === LoyaltyPointEntry::REDEEMED ? ['redeemed_points' => $membership->redeemed_points - $points] : []),
            ...($movement['type'] === LoyaltyPointEntry::EXPIRED ? ['expired_points' => $membership->expired_points - $points] : []),
        ]);

        return $entry;
    }

    /** When points made available on $day (Y-m-d) expire: $months later - never, for none. */
    public function expiryFrom(string $day, ?int $months): ?string
    {
        return $months ? CarbonImmutable::parse($day)->addMonthsNoOverflow($months)->toDateString() : null;
    }

    /** $points taken from $membership's lots, the soonest to expire first. */
    private function take(LoyaltyMembership $membership, int $points): void
    {
        foreach ($this->points->lotsLeft($membership) as $lot) {
            if ($points === 0) {
                return;
            }

            $taken = min($points, $lot->remaining);

            $this->points->setRemaining($lot, $lot->remaining - $taken);
            $points -= $taken;
        }
    }
}
