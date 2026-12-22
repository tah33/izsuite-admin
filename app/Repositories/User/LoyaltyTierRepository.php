<?php

namespace App\Repositories\User;

use App\Models\User\CustomerSubscription;
use App\Models\User\LoyaltyMembership;
use App\Models\User\LoyaltyPointEntry;
use App\Models\User\LoyaltyProgramme;
use App\Models\User\LoyaltyTier;
use App\Models\User\LoyaltyTierChange;
use App\Models\User\Workspace;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Doc 21 Phase F3a: loyalty tiers - a programme's, its members' tiers and
 * their changes - and what a tier measures: a member's eligible spending,
 * points earned and purchases over a period, and their customer
 * subscriptions running.
 */
class LoyaltyTierRepository
{
    public const PER_PAGE = 25;

    /** $programme's tiers, the first level first, each with how many members hold it - the closed not counted. */
    public function ofProgramme(LoyaltyProgramme $programme): Collection
    {
        return $programme->tiers()
            ->withCount(['memberships as members' => fn (Builder $query) => $query->where('status', '!=', LoyaltyMembership::CLOSED)])
            ->get();
    }

    /** Tier $id of $workspace, of a programme seen at $locationIds (every one for null), with its programme. */
    public function findFor(Workspace $workspace, int $id, ?array $locationIds): ?LoyaltyTier
    {
        return LoyaltyTier::query()
            ->where('workspace_id', $workspace->id)
            ->whereHas('programme', fn (Builder $query) => $query->seenAt($locationIds))
            ->with('programme')
            ->find($id);
    }

    public function create(array $data): LoyaltyTier
    {
        return LoyaltyTier::query()->create($data);
    }

    public function update(LoyaltyTier $tier, array $data): void
    {
        $tier->update($data);
    }

    public function delete(LoyaltyTier $tier): void
    {
        $tier->delete();
    }

    public function count(LoyaltyProgramme $programme): int
    {
        return $programme->tiers()->count();
    }

    /** $programme's tier at $level - or named $name, case aside - other than tier $except. */
    public function taken(LoyaltyProgramme $programme, string $column, int|string $value, ?int $except): ?LoyaltyTier
    {
        return LoyaltyTier::query()
            ->where('programme_id', $programme->id)
            ->when($column === 'name', fn (Builder $query) => $query->whereRaw('LOWER(name) = ?', [mb_strtolower((string) $value)]), fn (Builder $query) => $query->where($column, $value))
            ->when($except, fn (Builder $query) => $query->where('id', '!=', $except))
            ->first();
    }

    /** Whether a member holds $tier, or ever did. */
    public function everHeld(LoyaltyTier $tier): bool
    {
        return LoyaltyMembership::query()->where('tier_id', $tier->id)->exists()
            || LoyaltyTierChange::query()->where(fn ($query) => $query->where('from_tier_id', $tier->id)->orWhere('to_tier_id', $tier->id))->exists();
    }

    /**
     * $programme's members reviewed again at the next run - its tiers changed:
     * those reviewed since $yesterday taken back to it, so a month's first
     * review stays its first.
     */
    public function reviewAgain(LoyaltyProgramme $programme, string $yesterday): void
    {
        LoyaltyMembership::query()->where('programme_id', $programme->id)->where('tier_reviewed_on', '>', $yesterday)->update(['tier_reviewed_on' => $yesterday]);
    }

    /** The businesses with a programme that has tiers, or members holding one. */
    public function workspacesWithTiers(): Collection
    {
        return Workspace::query()
            ->whereIn('id', LoyaltyTier::query()->select('workspace_id'))
            ->get();
    }

    /**
     * Up to $limit active members of $workspace not yet reviewed on $today -
     * of active or paused programmes with tiers, or holding a tier - the
     * longest unreviewed first.
     */
    public function dueForReview(int $workspaceId, string $today, int $limit): Collection
    {
        return LoyaltyMembership::query()
            ->where('workspace_id', $workspaceId)
            ->where('status', LoyaltyMembership::ACTIVE)
            ->where(fn (Builder $query) => $query->whereNull('tier_reviewed_on')->orWhere('tier_reviewed_on', '<', $today))
            ->whereHas('programme', fn (Builder $query) => $query->whereIn('status', [LoyaltyProgramme::ACTIVE, LoyaltyProgramme::PAUSED]))
            ->where(fn (Builder $query) => $query->whereNotNull('tier_id')->orWhereIn('programme_id', LoyaltyTier::query()->select('programme_id')))
            ->orderByRaw('tier_reviewed_on IS NULL DESC')
            ->orderBy('tier_reviewed_on')
            ->orderBy('id')
            ->limit($limit)
            ->get(['id']);
    }

    /** Membership $id locked, with its programme, its tiers and its tier. */
    public function lockedForReview(int $id): ?LoyaltyMembership
    {
        return LoyaltyMembership::query()->lockForUpdate()->with(['programme.tiers', 'tier', 'contact:id,name,email'])->find($id);
    }

    /**
     * $membership's sales made available on or after $from - since it joined,
     * for none - each counted at what it was worth times the share of its
     * points it still holds, those spent on it no part of them: [spending,
     * purchases - those it still holds any points of]. The sales of a
     * membership merged into it count with its own (Phase J5b).
     *
     * @return array{0: string, 1: int}
     */
    public function salesOf(LoyaltyMembership $membership, ?string $from): array
    {
        $pending   = LoyaltyPointEntry::PENDING;
        $activated = LoyaltyPointEntry::ACTIVATED;
        $sales     = DB::table('loyalty_point_entries')
            ->whereIn('membership_id', LoyaltyMembershipRepository::withMerged($membership))
            ->whereNotNull('sales_document_id')
            ->where('type', '!=', LoyaltyPointEntry::REDEEMED)
            ->groupBy('sales_document_id')
            ->select('sales_document_id')
            ->selectRaw('SUM(CASE WHEN type = ? THEN COALESCE(value, 0) ELSE 0 END) as worth', [$pending])
            ->selectRaw('SUM(CASE WHEN type = ? THEN pending ELSE 0 END) as given', [$pending])
            ->selectRaw('SUM(points + pending) as held')
            ->havingRaw('SUM(CASE WHEN type = ? THEN pending ELSE 0 END) > 0', [$pending])
            ->havingRaw('MIN(CASE WHEN type = ? THEN occurred_on END) IS NOT NULL', [$activated])
            ->when($from !== null, fn ($query) => $query->havingRaw('MIN(CASE WHEN type = ? THEN occurred_on END) >= ?', [$activated, $from]));

        $row = DB::query()->fromSub($sales, 's')
            ->selectRaw('COALESCE(SUM(worth * held / given), 0) as spent, COALESCE(SUM(CASE WHEN held > 0 THEN 1 ELSE 0 END), 0) as bought')
            ->first();

        return [number_format(max(0, (float) $row->spent), 2, '.', ''), (int) $row->bought];
    }

    /** The points $membership - and those merged into it (Phase J5b) - was given on or after $from - since it joined, for none: earned, made available, less taken back; not adjustments. */
    public function pointsEarned(LoyaltyMembership $membership, ?string $from): int
    {
        return max(0, (int) DB::table('loyalty_point_entries')
            ->whereIn('membership_id', LoyaltyMembershipRepository::withMerged($membership))
            ->whereIn('type', [LoyaltyPointEntry::EARNED, LoyaltyPointEntry::ACTIVATED, LoyaltyPointEntry::REVERSED])
            ->when($from !== null, fn ($query) => $query->where('occurred_on', '>=', $from))
            ->sum('points'));
    }

    /** How many of contact $contactId's customer subscriptions are running: active, or cancelling at the end of their term. */
    public function subscriptionsRunning(int $workspaceId, int $contactId): int
    {
        return CustomerSubscription::query()
            ->where('workspace_id', $workspaceId)
            ->where('contact_id', $contactId)
            ->whereIn('status', [CustomerSubscription::ACTIVE, CustomerSubscription::CANCELLATION_SCHEDULED])
            ->count();
    }

    public function updateMembership(LoyaltyMembership $membership, array $data): void
    {
        $membership->forceFill($data)->save();
    }

    public function recordChange(array $data): LoyaltyTierChange
    {
        return LoyaltyTierChange::query()->create($data);
    }

    /** A page of $membership's tier changes, the latest first. */
    public function changes(LoyaltyMembership $membership, int $page): LengthAwarePaginator
    {
        return LoyaltyTierChange::query()
            ->where('membership_id', $membership->id)
            ->with(['fromTier:id,name', 'toTier:id,name', 'user:id,first_name,last_name'])
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);
    }
}
