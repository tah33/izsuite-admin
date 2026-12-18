<?php

namespace App\Repositories\User;

use App\Models\User\LoyaltyCoupon;
use App\Models\User\LoyaltyCouponItem;
use App\Models\User\Workspace;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/** Doc 21 Phase G1a: the queries on Loyalty's coupons. */
class LoyaltyCouponRepository
{
    public const PER_PAGE = 25;

    private const PEOPLE = 'id,first_name,last_name';

    /** A page of $workspace's coupons, the newest first: by name or code, and by where they stand on $today. */
    public function list(Workspace $workspace, array $filters, string $today, int $page): LengthAwarePaginator
    {
        $search = $filters['search'] ?? null;

        return LoyaltyCoupon::query()
            ->where('workspace_id', $workspace->id)
            ->when(filled($search), function (Builder $query) use ($search) {
                $like = '%'.addcslashes(trim($search), '%_\\').'%';

                $query->where(fn (Builder $query) => $query->where('name', 'like', $like)->orWhere('code', 'like', $like));
            })
            ->when($filters['status'] ?? null, fn (Builder $query, string $state) => $this->inState($query, $state, $today))
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);
    }

    public function findFor(Workspace $workspace, int $id): ?LoyaltyCoupon
    {
        return LoyaltyCoupon::query()
            ->where('workspace_id', $workspace->id)
            ->with([
                'groups:id,name', 'creator:'.self::PEOPLE, 'updater:'.self::PEOPLE,
                'items.item:id,name', 'items.category:id,name', 'items.brand:id,name',
            ])
            ->find($id);
    }

    /** Whether another of $workspace's coupons than $except has $code, in capitals. */
    public function codeTaken(Workspace $workspace, string $code, ?int $except = null): bool
    {
        return LoyaltyCoupon::query()->where('workspace_id', $workspace->id)->where('code', $code)->when($except, fn ($query) => $query->whereKeyNot($except))->exists();
    }

    public function create(array $data): LoyaltyCoupon
    {
        return LoyaltyCoupon::create($data);
    }

    public function update(LoyaltyCoupon $coupon, array $data): void
    {
        $coupon->update($data);
    }

    public function delete(LoyaltyCoupon $coupon): void
    {
        $coupon->delete();
    }

    public function syncGroups(LoyaltyCoupon $coupon, array $ids): void
    {
        $coupon->groups()->sync($ids);
    }

    public function replaceItems(LoyaltyCoupon $coupon, array $rows): void
    {
        LoyaltyCouponItem::query()->where('coupon_id', $coupon->id)->delete();

        foreach ($rows as $row) {
            LoyaltyCouponItem::create([...$row, 'coupon_id' => $coupon->id]);
        }
    }

    /** $query narrowed to the coupons that stand in $state on $today. */
    private function inState(Builder $query, string $state, string $today): Builder
    {
        return match ($state) {
            LoyaltyCoupon::SCHEDULED => $query->where('status', LoyaltyCoupon::ACTIVE)->where('starts_on', '>', $today),
            LoyaltyCoupon::EXPIRED   => $query->where('status', LoyaltyCoupon::ACTIVE)->where('ends_on', '<', $today)
                ->where(fn (Builder $query) => $query->whereNull('starts_on')->orWhere('starts_on', '<=', $today)),
            LoyaltyCoupon::ACTIVE    => $query->where('status', LoyaltyCoupon::ACTIVE)
                ->where(fn (Builder $query) => $query->whereNull('starts_on')->orWhere('starts_on', '<=', $today))
                ->where(fn (Builder $query) => $query->whereNull('ends_on')->orWhere('ends_on', '>=', $today)),
            default                  => $query->where('status', $state),
        };
    }
}
