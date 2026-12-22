<?php

namespace App\Repositories\User;

use App\Models\User\LoyaltyMembership;
use App\Models\User\LoyaltyPointEntry;
use App\Models\User\LoyaltyPointLot;
use App\Models\User\LoyaltyProgramme;
use App\Models\User\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Doc 21 Phase F2a: the loyalty point ledger - its entries, never changed
 * once written - and the lots that hold a membership's available points.
 */
class LoyaltyPointRepository
{
    public const PER_PAGE = 25;

    /** A page of $membership's ledger, the latest first, with who made each entry and the sale it is for. */
    public function entries(LoyaltyMembership $membership, int $page): LengthAwarePaginator
    {
        return LoyaltyPointEntry::query()
            ->where('membership_id', $membership->id)
            ->with(['user:id,first_name,last_name', 'salesDocument:id,type,number', 'ecommerceOrder:id,number'])
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);
    }

    /**
     * Doc 21 Phase I3a: how $workspace's points moved from $from to $to
     * (Y-m-d) - in programmes seen at $filters['location_ids'] (every one for
     * null), in programme_id's alone and those of customer group group_id's
     * customers, with them. Issued: earned, at once or pending as a sale made
     * them, and added by hand, by a journey or a referral - pending ones made
     * usable are not issued again; taken back by credit notes and voids;
     * redeemed on sales and for rewards; and given back of those.
     *
     * @return array{issued: int, taken_back: int, redeemed: int, given_back: int}
     */
    public function moved(Workspace $workspace, array $filters, string $from, string $to): array
    {
        $row = LoyaltyPointEntry::query()
            ->where('workspace_id', $workspace->id)
            ->where('occurred_on', '>=', $from)
            ->where('occurred_on', '<', CarbonImmutable::parse($to)->addDay()->toDateString())
            ->when($filters['location_ids'] !== null, fn (Builder $query) => $query->whereIn('programme_id', LoyaltyProgramme::query()->seenAt($filters['location_ids'])->select('id')))
            ->when($filters['programme_id'] ?? null, fn (Builder $query, $id) => $query->where('programme_id', (int) $id))
            ->when($filters['group_id'] ?? null, fn (Builder $query, $id) => $query->whereIn('contact_id', CustomerGroupRepository::contactsOf((int) $id)))
            ->toBase()
            ->selectRaw('SUM(CASE WHEN type = ? THEN points WHEN type = ? THEN pending WHEN type = ? AND points > 0 THEN points ELSE 0 END) AS issued', [LoyaltyPointEntry::EARNED, LoyaltyPointEntry::PENDING, LoyaltyPointEntry::ADJUSTMENT])
            ->selectRaw('SUM(CASE WHEN type = ? THEN -(points + pending) ELSE 0 END) AS taken_back', [LoyaltyPointEntry::REVERSED])
            ->selectRaw('SUM(CASE WHEN type = ? AND points < 0 THEN -points ELSE 0 END) AS redeemed', [LoyaltyPointEntry::REDEEMED])
            ->selectRaw('SUM(CASE WHEN type = ? AND points > 0 THEN points ELSE 0 END) AS given_back', [LoyaltyPointEntry::REDEEMED])
            ->first();

        return array_map('intval', (array) $row);
    }

    public function record(array $data): LoyaltyPointEntry
    {
        return LoyaltyPointEntry::create($data);
    }

    /** Whether $membership - or one merged into it (Phase J5b) - had an entry for $rule on or after $since (Y-m-d). */
    public function hasRuleSince(LoyaltyMembership $membership, string $rule, string $since): bool
    {
        return LoyaltyPointEntry::query()->whereIn('membership_id', LoyaltyMembershipRepository::withMerged($membership))->where('rule', $rule)->whereDate('occurred_on', '>=', $since)->exists();
    }

    public function addLot(array $data): LoyaltyPointLot
    {
        return LoyaltyPointLot::create($data);
    }

    public function setRemaining(LoyaltyPointLot $lot, int $remaining): void
    {
        $lot->update(['remaining' => $remaining]);
    }

    /** Doc 21 Phase J5b: $from's lots $to's from now on - what is left in each, and its day to expire, as they are. */
    public function moveLots(LoyaltyMembership $from, LoyaltyMembership $to): void
    {
        LoyaltyPointLot::query()->where('membership_id', $from->id)->update(['membership_id' => $to->id]);
    }

    /** $membership's lots with points left, the soonest to expire first - those that never expire last. */
    public function lotsLeft(LoyaltyMembership $membership): Collection
    {
        return $this->left($membership)
            ->orderByRaw('expires_on is null')
            ->orderBy('expires_on')
            ->orderBy('id')
            ->get();
    }

    /** $membership's lots with points left whose day to expire is $today (Y-m-d) or before, the earliest first. */
    public function lotsExpiring(LoyaltyMembership $membership, string $today): Collection
    {
        return $this->left($membership)
            ->whereNotNull('expires_on')
            ->whereDate('expires_on', '<=', $today)
            ->orderBy('expires_on')
            ->orderBy('id')
            ->get();
    }

    /** The soonest of $membership's points to expire: how many, and the day - none while none of its points expire. */
    public function nextExpiry(LoyaltyMembership $membership): ?array
    {
        $first = $this->left($membership)->whereNotNull('expires_on')->min('expires_on');

        if ($first === null) {
            return null;
        }

        $day = substr((string) $first, 0, 10);

        return ['points' => (int) $this->left($membership)->whereDate('expires_on', $day)->sum('remaining'), 'on' => $day];
    }

    /** The businesses with points left whose day to expire is before $day (Y-m-d): each is looked at in its own today. */
    public function workspacesExpiringBefore(string $day): Collection
    {
        return Workspace::query()
            ->whereIn('id', LoyaltyPointLot::query()
                ->join('loyalty_memberships', 'loyalty_memberships.id', '=', 'loyalty_point_lots.membership_id')
                ->where('loyalty_point_lots.remaining', '>', 0)
                ->whereNotNull('loyalty_point_lots.expires_on')
                ->whereDate('loyalty_point_lots.expires_on', '<', $day)
                ->select('loyalty_memberships.workspace_id'))
            ->orderBy('id')
            ->get();
    }

    /** Up to $limit of business $workspaceId's memberships with points whose day to expire is $today (Y-m-d) or before. */
    public function expiringIn(int $workspaceId, string $today, int $limit): Collection
    {
        return LoyaltyMembership::query()
            ->where('workspace_id', $workspaceId)
            ->whereHas('lots', fn (Builder $query) => $query->where('remaining', '>', 0)->whereNotNull('expires_on')->whereDate('expires_on', '<=', $today))
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    /**
     * Doc 21 Phase J5a: the points business $workspaceId's members have left
     * whose day to expire is $today (Y-m-d) or before - those expiringIn()
     * finds - and how many members hold them.
     *
     * @return array{points: int, members: int}
     */
    public function pastTheirDay(int $workspaceId, string $today): array
    {
        $row = LoyaltyPointLot::query()
            ->join('loyalty_memberships', 'loyalty_memberships.id', '=', 'loyalty_point_lots.membership_id')
            ->where('loyalty_memberships.workspace_id', $workspaceId)
            ->where('loyalty_point_lots.remaining', '>', 0)
            ->whereNotNull('loyalty_point_lots.expires_on')
            ->whereDate('loyalty_point_lots.expires_on', '<=', $today)
            ->selectRaw('coalesce(sum(loyalty_point_lots.remaining), 0) as points, count(distinct loyalty_point_lots.membership_id) as members')
            ->first();

        return ['points' => (int) $row->points, 'members' => (int) $row->members];
    }

    private function left(LoyaltyMembership $membership): Builder
    {
        return LoyaltyPointLot::query()->where('membership_id', $membership->id)->where('remaining', '>', 0);
    }
}
