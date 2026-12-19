<?php

namespace App\Repositories\User;

use App\Models\User\LoyaltyReferralProgramme;
use App\Models\User\Workspace;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/** Doc 21 Phase H3a: the queries on Loyalty's referral programmes. */
class LoyaltyReferralProgrammeRepository
{
    public const PER_PAGE = 25;

    private const PEOPLE = 'id,first_name,last_name';

    private const COUPON = 'id,name,code,status';

    private const PROGRAMME = 'id,name,points_name,status';

    /** A page of $workspace's programmes, the newest first: by name, and by where they stand on $today. */
    public function list(Workspace $workspace, array $filters, string $today, int $page): LengthAwarePaginator
    {
        $search = $filters['search'] ?? null;

        return LoyaltyReferralProgramme::query()
            ->where('workspace_id', $workspace->id)
            ->when(filled($search), fn (Builder $query) => $query->where('name', 'like', '%'.addcslashes(trim($search), '%_\\').'%'))
            ->when($filters['status'] ?? null, fn (Builder $query, string $state) => $this->inState($query, $state, $today))
            ->withCount('referrals')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);
    }

    public function findFor(Workspace $workspace, int $id): ?LoyaltyReferralProgramme
    {
        return LoyaltyReferralProgramme::query()
            ->where('workspace_id', $workspace->id)
            ->with([
                'referrerCoupon:'.self::COUPON, 'referredCoupon:'.self::COUPON,
                'referrerProgramme:'.self::PROGRAMME, 'referredProgramme:'.self::PROGRAMME,
                'creator:'.self::PEOPLE, 'updater:'.self::PEOPLE,
            ])
            ->withCount('referrals')
            ->find($id);
    }

    /** $programme as it is now, locked until the transaction ends. */
    public function locked(LoyaltyReferralProgramme $programme): ?LoyaltyReferralProgramme
    {
        return LoyaltyReferralProgramme::query()->lockForUpdate()->find($programme->id);
    }

    /** $workspace's active programme other than $except, if one is - locked until the transaction ends. */
    public function activeOther(Workspace $workspace, ?int $except): ?LoyaltyReferralProgramme
    {
        return LoyaltyReferralProgramme::query()
            ->where('workspace_id', $workspace->id)
            ->where('status', LoyaltyReferralProgramme::ACTIVE)
            ->when($except, fn (Builder $query) => $query->whereKeyNot($except))
            ->lockForUpdate()
            ->first();
    }

    /** $workspace's programme taking referrals on $today - active and running that day - with what each side is given: locked until the transaction ends, when $lock. */
    public function taking(int $workspaceId, string $today, bool $lock = false): ?LoyaltyReferralProgramme
    {
        $programme = LoyaltyReferralProgramme::query()
            ->where('workspace_id', $workspaceId)
            ->where('status', LoyaltyReferralProgramme::ACTIVE)
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())
            ->with(['referrerCoupon', 'referredCoupon', 'referrerProgramme:'.self::PROGRAMME, 'referredProgramme:'.self::PROGRAMME])
            ->first();

        return $programme?->takesOn($today) ? $programme : null;
    }

    /** How many of $workspace's programmes are active. */
    public function activeCount(Workspace $workspace): int
    {
        return LoyaltyReferralProgramme::query()->where('workspace_id', $workspace->id)->where('status', LoyaltyReferralProgramme::ACTIVE)->count();
    }

    public function create(array $data): LoyaltyReferralProgramme
    {
        return LoyaltyReferralProgramme::create($data);
    }

    public function update(LoyaltyReferralProgramme $programme, array $data): void
    {
        $programme->update($data);
    }

    public function delete(LoyaltyReferralProgramme $programme): void
    {
        $programme->delete();
    }

    /** $query narrowed to the programmes standing in $state on $today. */
    private function inState(Builder $query, string $state, string $today): void
    {
        $active = fn (Builder $query) => $query->where('status', LoyaltyReferralProgramme::ACTIVE);

        match ($state) {
            LoyaltyReferralProgramme::SCHEDULED => $active($query)->whereDate('starts_on', '>', $today),
            LoyaltyReferralProgramme::OVER      => $active($query)->whereDate('ends_on', '<', $today),
            LoyaltyReferralProgramme::ACTIVE    => $active($query)
                ->where(fn (Builder $query) => $query->whereNull('starts_on')->orWhereDate('starts_on', '<=', $today))
                ->where(fn (Builder $query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today)),
            default => $query->where('status', $state),
        };
    }
}
