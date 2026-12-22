<?php

namespace App\Services\Api\Loyalty;

use App\Enums\ItemLabel;
use App\Models\User\LoyaltyCoupon;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerGroupRepository;
use App\Repositories\User\EcommerceDiscountRepository;
use App\Repositories\User\ItemLabelRepository;
use App\Repositories\User\LoyaltyCouponRedemptionRepository;
use App\Repositories\User\LoyaltyCouponRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Services\User\Apps\WorkspaceApps;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Doc 21 Phase G1a: Loyalty's coupons (21.26) - listed, added, changed and
 * deleted. A code is one across the coupons and eCommerce's discount codes,
 * kept in capitals. Free shipping is for the Online Store. A channel needs
 * its app. A coupon once active is kept, with its history: disabled, not
 * made a draft again or deleted. Phase G2a applies coupons to sales. Phase
 * J5a: Loyalty may go off with all of them disabled (21.37).
 */
class LoyaltyCouponService
{
    public function __construct(
        protected LoyaltyCouponRepository $coupons,
        protected LoyaltyCouponRedemptionRepository $redemptions,
        protected EcommerceDiscountRepository $discounts,
        protected LoyaltyProgrammeParts $parts,
        protected CustomerGroupRepository $groups,
        protected ItemLabelRepository $labels,
        protected BusinessCalendar $calendar,
    ) {}

    public function list(Workspace $workspace, array $filters): LengthAwarePaginator
    {
        $today = $this->today($workspace);
        $page  = $this->coupons->list($workspace, $filters, $today, (int) ($filters['page'] ?? 1));

        foreach ($page->items() as $coupon) {
            $coupon->currentState = $coupon->stateOn($today);
        }

        return $page;
    }

    public function options(Workspace $workspace): array
    {
        return [
            'channels'   => $this->channels($workspace),
            'groups'     => $this->groups->list($workspace, null),
            'categories' => $this->labels->allFor($workspace, ItemLabel::Category),
            'brands'     => $workspace->brands_enabled ? $this->labels->allFor($workspace, ItemLabel::Brand) : collect(),
        ];
    }

    public function find(Workspace $workspace, int $id): LoyaltyCoupon
    {
        $coupon = $this->coupons->findFor($workspace, $id) ?? abort(404, 'Coupon not found.');
        $coupon->currentState = $coupon->stateOn($this->today($workspace));

        return $coupon;
    }

    /** A page of coupon $id's uses, the latest first (Doc 21 Phase G2a). */
    public function redemptions(Workspace $workspace, int $id, int $page): LengthAwarePaginator
    {
        $coupon = $this->coupons->findFor($workspace, $id) ?? abort(404, 'Coupon not found.');

        return $this->redemptions->list($coupon, $page);
    }

    public function create(Workspace $workspace, User $user, array $data): LoyaltyCoupon
    {
        if ($data['status'] === LoyaltyCoupon::DISABLED) {
            throw ValidationException::withMessages(['status' => 'Add it as a draft, or active.']);
        }

        $parts = $this->parts($workspace, $data, null);

        return DB::transaction(function () use ($workspace, $user, $parts) {
            $coupon = $this->coupons->create([
                ...$parts['fields'], 'workspace_id' => $workspace->id, 'created_by' => $user->id, 'updated_by' => $user->id,
                'activated_at' => $parts['fields']['status'] === LoyaltyCoupon::ACTIVE ? now() : null,
            ]);
            $this->save($coupon, $parts);

            ActivityLogService::record('created', "Added coupon {$coupon->name} ({$coupon->code})", $coupon, ['source' => 'api']);

            return $this->find($workspace, $coupon->id);
        });
    }

    public function update(Workspace $workspace, User $user, int $id, array $data): LoyaltyCoupon
    {
        $coupon = $this->find($workspace, $id);

        if ($data['status'] === LoyaltyCoupon::DRAFT && $coupon->activated_at !== null) {
            throw ValidationException::withMessages(['status' => 'It has been active: disable it instead.']);
        }

        $parts = $this->parts($workspace, $data, $coupon);

        return DB::transaction(function () use ($workspace, $user, $coupon, $parts) {
            $this->coupons->update($coupon, [
                ...$parts['fields'], 'updated_by' => $user->id,
                'activated_at' => $coupon->activated_at ?? ($parts['fields']['status'] === LoyaltyCoupon::ACTIVE ? now() : null),
            ]);
            $this->save($coupon, $parts);

            ActivityLogService::record('updated', "Changed coupon {$coupon->name} ({$coupon->code})", $coupon, ['source' => 'api']);

            return $this->find($workspace, $coupon->id);
        });
    }

    public function delete(Workspace $workspace, int $id): void
    {
        $coupon = $this->find($workspace, $id);

        if ($coupon->activated_at !== null) {
            throw ValidationException::withMessages(['status' => 'It has been active: it is kept, with its history. Disable it instead.']);
        }

        DB::transaction(function () use ($coupon) {
            $this->coupons->delete($coupon);

            ActivityLogService::record('deleted', "Deleted coupon {$coupon->name} ({$coupon->code})", $coupon, ['source' => 'api']);
        });
    }

    /** Doc 21 Phase J5a: how many coupons disableAll() would disable. */
    public function standing(Workspace $workspace): int
    {
        return $this->coupons->standingCount($workspace, $this->today($workspace));
    }

    /**
     * Doc 21 Phase J5a (21.37): the business's active coupons, and those that
     * start later, disabled as Loyalty is turned off - each logged. The codes
     * given to one customer each stay theirs. How many.
     */
    public function disableAll(Workspace $workspace, User $user): int
    {
        return DB::transaction(function () use ($workspace, $user) {
            $coupons = $this->coupons->lockStanding($workspace, $this->today($workspace));

            foreach ($coupons as $coupon) {
                $this->coupons->update($coupon, ['status' => LoyaltyCoupon::DISABLED, 'updated_by' => $user->id]);

                ActivityLogService::record('updated', "Disabled coupon {$coupon->name} ({$coupon->code}): Loyalty was turned off", $coupon, ['source' => 'api'], $user);
            }

            return $coupons->count();
        });
    }

    /** The channels whose apps are on. */
    private function channels(Workspace $workspace): array
    {
        $apps = WorkspaceApps::for($workspace);

        return array_values(array_filter(array_keys(LoyaltyCoupon::CHANNELS), fn (string $channel) => $apps->has(LoyaltyCoupon::CHANNEL_APPS[$channel])));
    }

    /** $data checked against the business: its fields, groups and items to save. */
    private function parts(Workspace $workspace, array $data, ?LoyaltyCoupon $coupon): array
    {
        $code = mb_strtoupper(trim($data['code']));

        if ($this->coupons->codeTaken($workspace, $code, $coupon?->id)) {
            throw ValidationException::withMessages(['code' => 'Another coupon has this code: choose another.']);
        }

        if ($this->discounts->codeTaken($workspace, $code)) {
            throw ValidationException::withMessages(['code' => "One of your online store's discounts has this code: choose another."]);
        }

        $channels = array_values(array_unique($data['channels']));
        $off      = array_diff($channels, $this->channels($workspace), $coupon?->channels ?? []);

        if ($off !== []) {
            throw ValidationException::withMessages(['channels' => LoyaltyCoupon::CHANNELS[reset($off)].' needs its app: turn it on in the Apps Center first.']);
        }

        $type = $data['discount_type'];

        if ($type === LoyaltyCoupon::FREE_SHIPPING && ! in_array('store', $channels, true)) {
            throw ValidationException::withMessages(['discount_type' => 'Free shipping is for the Online Store: choose it among its channels.']);
        }

        // Doc 21 Phase G4a: a free item is one of those it is for.
        if ($type === LoyaltyCoupon::FREE_ITEM && (bool) $data['all_items']) {
            throw ValidationException::withMessages(['all_items' => 'A free item is one of those it is for: choose its items, categories or brands.']);
        }

        $usage    = $data['usage_limit'] ?? null;
        $customer = $data['per_customer_limit'] ?? null;

        if ($usage !== null && $customer !== null && (int) $customer > (int) $usage) {
            throw ValidationException::withMessages(['per_customer_limit' => 'Allow one customer no more uses than it has in all.']);
        }

        $ends = $data['ends_on'] ?? null;

        // Made active, or its last day moved while active: that day not passed.
        if ($data['status'] === LoyaltyCoupon::ACTIVE && $ends !== null && $ends < $this->today($workspace)
            && ($coupon?->status !== LoyaltyCoupon::ACTIVE || $coupon->ends_on?->toDateString() !== $ends)) {
            throw ValidationException::withMessages(['ends_on' => 'Its last day has passed: choose a later one, or none.']);
        }

        $all   = (bool) $data['all_customers'];
        $every = (bool) $data['all_items'];

        return [
            'fields' => [
                'name'               => trim($data['name']),
                'code'               => $code,
                'discount_type'      => $type,
                'discount_value'     => in_array($type, [LoyaltyCoupon::FREE_SHIPPING, LoyaltyCoupon::FREE_ITEM], true) ? null : $data['discount_value'],
                'max_discount'       => $type === LoyaltyCoupon::PERCENTAGE ? ($data['max_discount'] ?? null) : null,
                'starts_on'          => $data['starts_on'] ?? null,
                'ends_on'            => $ends,
                'channels'           => $channels,
                'all_customers'      => $all,
                'all_items'          => $every,
                'minimum'            => $data['minimum'] ?? null,
                'usage_limit'        => $usage,
                'per_customer_limit' => $customer,
                'combines'           => (bool) ($data['combines'] ?? false),
                'status'             => $data['status'],
            ],
            'groups' => $this->parts->groups($workspace, $all, $data['group_ids'] ?? []),
            'items'  => $every ? [] : $this->items($workspace, $data['items'] ?? []),
        ];
    }

    /** Its items, categories and brands: at least one when not the whole sale. */
    private function items(Workspace $workspace, array $items): array
    {
        return $items === []
            ? throw ValidationException::withMessages(['items' => 'Choose the items, categories or brands it is for, or the whole sale.'])
            : $this->parts->subjects($workspace, $items, 'items');
    }

    private function save(LoyaltyCoupon $coupon, array $parts): void
    {
        $this->coupons->syncGroups($coupon, $parts['groups']);
        $this->coupons->replaceItems($coupon, $parts['items']);
    }

    private function today(Workspace $workspace): string
    {
        return $this->calendar->today($workspace)->toDateString();
    }
}
