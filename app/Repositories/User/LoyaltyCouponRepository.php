<?php

namespace App\Repositories\User;

use App\Models\User\LoyaltyCoupon;
use App\Models\User\LoyaltyCouponItem;
use App\Models\User\Workspace;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Doc 21 Phase G1a: the queries on Loyalty's coupons - and, from Phase G2a, those of taking one on a sale. */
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
            // Doc 21 Phase G4a: a code of one customer's own - a reward's - is on their page, not here.
            ->whereNull('contact_id')
            ->when(filled($search), function (Builder $query) use ($search) {
                $like = '%'.addcslashes(trim($search), '%_\\').'%';

                $query->where(fn (Builder $query) => $query->where('name', 'like', $like)->orWhere('code', 'like', $like));
            })
            ->when($filters['status'] ?? null, fn (Builder $query, string $state) => $this->inState($query, $state, $today))
            ->withCount(['redemptions as uses' => fn ($query) => $this->used($query)])
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);
    }

    /** Doc 21 Phase I3a: how many of $workspace's coupons run on $today - those list() has Active - and, with $groupId, that customer group's customers may use. */
    public function runningCount(Workspace $workspace, string $today, ?int $groupId = null): int
    {
        return $this->inState(LoyaltyCoupon::query()->where('workspace_id', $workspace->id)->whereNull('contact_id'), LoyaltyCoupon::ACTIVE, $today)
            ->when($groupId, fn (Builder $query) => $query->where(fn (Builder $query) => $query->where('all_customers', true)->orWhereHas('groups', fn (Builder $query) => $query->whereKey($groupId))))
            ->count();
    }

    /** Doc 21 Phase J5a: how many of $workspace's own coupons are active on $today or start later. */
    public function standingCount(Workspace $workspace, string $today): int
    {
        return $this->standing($workspace, $today)->whereNull('contact_id')->count();
    }

    /** Doc 21 Phase J5a: how many codes given to one customer each - for a reward, a referral or by a journey - they may still use on $today. */
    public function givenCount(Workspace $workspace, string $today): int
    {
        return $this->standing($workspace, $today)->whereNotNull('contact_id')->whereDoesntHave('redemptions', fn (Builder $redemptions) => self::used($redemptions))->count();
    }

    /** Doc 21 Phase J5a: the coupons standingCount() counts, locked until the transaction ends, the first made first. */
    public function lockStanding(Workspace $workspace, string $today): Collection
    {
        return $this->standing($workspace, $today)->whereNull('contact_id')->orderBy('id')->lockForUpdate()->get();
    }

    public function findFor(Workspace $workspace, int $id): ?LoyaltyCoupon
    {
        return LoyaltyCoupon::query()
            ->where('workspace_id', $workspace->id)
            ->with([
                'groups:id,name', 'contact:id,name', 'creator:'.self::PEOPLE, 'updater:'.self::PEOPLE,
                'items.item:id,name', 'items.category:id,name', 'items.brand:id,name',
            ])
            ->withCount(['redemptions as uses' => fn ($query) => $this->used($query)])
            ->find($id);
    }

    /** Whether another of $workspace's coupons than $except has $code, in capitals. */
    public function codeTaken(Workspace $workspace, string $code, ?int $except = null): bool
    {
        return LoyaltyCoupon::query()->where('workspace_id', $workspace->id)->where('code', $code)->when($except, fn ($query) => $query->whereKeyNot($except))->exists();
    }

    /** $workspace's coupon with $code, in capitals, with what it is for - locked until the transaction ends, when $lock. */
    public function findByCode(Workspace $workspace, string $code, bool $lock = false): ?LoyaltyCoupon
    {
        return LoyaltyCoupon::query()
            ->where('workspace_id', $workspace->id)
            ->where('code', $code)
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())
            ->with('items')
            ->first();
    }

    /** $workspace's coupon $id, locked until the transaction ends: a sale taking it is checked against its uses alone. */
    public function findLocked(Workspace $workspace, int $id): ?LoyaltyCoupon
    {
        return LoyaltyCoupon::query()->where('workspace_id', $workspace->id)->lockForUpdate()->find($id);
    }

    /** Whether $contactId is in one of $coupon's customer groups. */
    public function forCustomer(LoyaltyCoupon $coupon, int $contactId): bool
    {
        // Doc 21 Phase G4a: a code of one customer's own is theirs alone.
        if ($coupon->contact_id !== null) {
            return (int) $coupon->contact_id === $contactId;
        }

        return DB::table('customer_group_contacts')
            ->whereIn('customer_group_id', DB::table('loyalty_coupon_groups')->where('coupon_id', $coupon->id)->select('customer_group_id'))
            ->where('contact_id', $contactId)
            ->exists();
    }

    /**
     * $coupon's uses - its sales made and not voided - in all, or $contactId's.
     * Read under a shared lock when $lock (Phase G2e) - as a sale is made, its
     * coupon locked - so they are counted as they stand, not as the
     * transaction first saw them.
     */
    public function uses(LoyaltyCoupon $coupon, ?int $contactId = null, bool $lock = false): int
    {
        return $this->used($coupon->redemptions())
            ->when($contactId !== null, fn ($query) => $query->where('contact_id', $contactId))
            ->when($lock, fn ($query) => $query->sharedLock())
            ->count();
    }

    /** The category and brand of each of $workspace's items in $ids, by item. @return array<int, array{category_id: ?int, brand_id: ?int}> */
    public function itemKinds(Workspace $workspace, array $ids): array
    {
        return DB::table('items')
            ->where('workspace_id', $workspace->id)
            ->whereIn('id', array_values(array_unique($ids)))
            ->get(['id', 'category_id', 'brand_id'])
            ->mapWithKeys(fn (object $item) => [(int) $item->id => [
                'category_id' => $item->category_id === null ? null : (int) $item->category_id,
                'brand_id'    => $item->brand_id === null ? null : (int) $item->brand_id,
            ]])
            ->all();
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

    /** Doc 21 Phase G4c: the coupons a journey's codes may take their terms from - the business's own, not one customer's, and not disabled. */
    public function termsFor(Workspace $workspace): Collection
    {
        return LoyaltyCoupon::query()->where('workspace_id', $workspace->id)->whereNull('contact_id')->where('status', '!=', LoyaltyCoupon::DISABLED)->orderBy('name')->get(['id', 'name', 'code', 'status']);
    }

    /** Doc 21 Phase G4c: code $id, while it is active, running on $today and unused. */
    public function running(Workspace $workspace, int $id, string $today): ?LoyaltyCoupon
    {
        return LoyaltyCoupon::query()
            ->where('workspace_id', $workspace->id)
            ->where('status', LoyaltyCoupon::ACTIVE)
            ->where(fn (Builder $query) => $query->whereNull('starts_on')->orWhereDate('starts_on', '<=', $today))
            ->where(fn (Builder $query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today))
            ->whereDoesntHave('redemptions', fn (Builder $redemptions) => self::used($redemptions))
            ->find($id);
    }

    /** $query of redemptions narrowed to the uses: redeemed, and not released. */
    public static function used(Builder|HasMany $query): Builder|HasMany
    {
        return $query->whereNotNull('redeemed_at')->whereNull('released_at');
    }

    /** $workspace's active coupons whose last day is not past on $today: running, or starting later. */
    private function standing(Workspace $workspace, string $today): Builder
    {
        return LoyaltyCoupon::query()
            ->where('workspace_id', $workspace->id)
            ->where('status', LoyaltyCoupon::ACTIVE)
            ->where(fn (Builder $query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today));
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
