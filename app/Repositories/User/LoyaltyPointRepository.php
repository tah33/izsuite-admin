<?php

namespace App\Repositories\User;

use App\Models\User\LoyaltyMembership;
use App\Models\User\LoyaltyPointEntry;
use App\Models\User\LoyaltyPointLot;
use App\Models\User\Workspace;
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

    public function record(array $data): LoyaltyPointEntry
    {
        return LoyaltyPointEntry::create($data);
    }

    /** Whether $membership had an entry for $rule on or after $since (Y-m-d). */
    public function hasRuleSince(LoyaltyMembership $membership, string $rule, string $since): bool
    {
        return LoyaltyPointEntry::query()->where('membership_id', $membership->id)->where('rule', $rule)->whereDate('occurred_on', '>=', $since)->exists();
    }

    public function addLot(array $data): LoyaltyPointLot
    {
        return LoyaltyPointLot::create($data);
    }

    public function setRemaining(LoyaltyPointLot $lot, int $remaining): void
    {
        $lot->update(['remaining' => $remaining]);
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

    private function left(LoyaltyMembership $membership): Builder
    {
        return LoyaltyPointLot::query()->where('membership_id', $membership->id)->where('remaining', '>', 0);
    }
}
