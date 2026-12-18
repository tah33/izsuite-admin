<?php

namespace App\Repositories\User;

use App\Models\User\LoyaltyMembership;
use App\Models\User\LoyaltyProgramme;
use App\Models\User\LoyaltyReward;
use App\Models\User\LoyaltyRewardRedemption;
use App\Models\User\Workspace;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Doc 21 Phase G4a: loyalty programmes' rewards and the rewards members
 * redeemed (21.24).
 */
class LoyaltyRewardRepository
{
    public const PER_PAGE = 20;

    /** $programme's rewards, the fewest points first, each with its redemptions not cancelled. */
    public function ofProgramme(LoyaltyProgramme $programme): Collection
    {
        return $this->counted(LoyaltyReward::query()->where('programme_id', $programme->id))
            ->orderBy('points')
            ->orderBy('name')
            ->get();
    }

    public function findFor(Workspace $workspace, int $id): ?LoyaltyReward
    {
        return LoyaltyReward::query()->where('workspace_id', $workspace->id)->find($id);
    }

    /** $reward as the list gives it. */
    public function fresh(LoyaltyReward $reward): LoyaltyReward
    {
        return $this->counted(LoyaltyReward::query())->findOrFail($reward->id);
    }

    public function count(LoyaltyProgramme $programme): int
    {
        return LoyaltyReward::query()->where('programme_id', $programme->id)->count();
    }

    /** Whether another of $programme's rewards than $except is named $name. */
    public function nameTaken(LoyaltyProgramme $programme, string $name, ?int $except): bool
    {
        return LoyaltyReward::query()
            ->where('programme_id', $programme->id)
            ->where('name', $name)
            ->when($except, fn (Builder $query) => $query->whereKeyNot($except))
            ->exists();
    }

    public function create(array $data): LoyaltyReward
    {
        return LoyaltyReward::create($data);
    }

    public function update(LoyaltyReward $reward, array $data): void
    {
        $reward->update($data);
    }

    public function delete(LoyaltyReward $reward): void
    {
        $reward->delete();
    }

    /** Whether a member ever redeemed $reward. */
    public function everRedeemed(LoyaltyReward $reward): bool
    {
        return $reward->redemptions()->exists();
    }

    /** $membership's rewards redeemed, the latest first. */
    public function redemptionsOf(LoyaltyMembership $membership, int $page): LengthAwarePaginator
    {
        return $this->detailed(LoyaltyRewardRedemption::query()->where('membership_id', $membership->id))
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);
    }

    /** $membership's redemption $id - locked, when $lock. */
    public function findRedemption(LoyaltyMembership $membership, int $id, bool $lock = false): ?LoyaltyRewardRedemption
    {
        return LoyaltyRewardRedemption::query()
            ->where('membership_id', $membership->id)
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())
            ->with('reward:id,name')
            ->find($id);
    }

    /** Redemption $id as its row shows it. */
    public function redemption(int $id): LoyaltyRewardRedemption
    {
        return $this->detailed(LoyaltyRewardRedemption::query())->findOrFail($id);
    }

    public function createRedemption(array $data): LoyaltyRewardRedemption
    {
        return LoyaltyRewardRedemption::create($data);
    }

    public function updateRedemption(LoyaltyRewardRedemption $redemption, array $data): void
    {
        $redemption->update($data);
    }

    private function counted(Builder $query): Builder
    {
        return $query->with('item:id,name')
            ->withCount(['redemptions as redeemed' => fn ($redeemed) => $redeemed->where('status', '!=', LoyaltyRewardRedemption::CANCELLED)]);
    }

    /** With its reward, who redeemed it and its code - with its uses. */
    private function detailed(Builder $query): Builder
    {
        return $query->with([
            'reward:id,name,kind',
            'creator:id,first_name,last_name',
            'coupon' => fn ($coupon) => $coupon->select('id', 'code', 'ends_on', 'status')
                ->withCount(['redemptions as uses' => fn ($uses) => LoyaltyCouponRepository::used($uses)]),
        ]);
    }
}
