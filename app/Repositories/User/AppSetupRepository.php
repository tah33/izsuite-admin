<?php

namespace App\Repositories\User;

use App\Models\User\CatalogProduct;
use App\Models\User\CustomerPlan;
use App\Models\User\Item;
use App\Models\User\LoyaltyCoupon;
use App\Models\User\LoyaltyGiftCard;
use App\Models\User\LoyaltyProgramme;
use App\Models\User\LoyaltyReferralProgramme;
use App\Models\User\PosRegister;
use App\Models\User\Storefront;
use App\Models\User\Workspace;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Whether a business has what an app needs before its first use (Doc 13
 * section 7), read from its records: each a yes or a no. What it set aside
 * for a while - a register under maintenance, a plan off sale, a programme
 * paused - it has; a draft, or what is over, it has not.
 */
class AppSetupRepository
{
    /** A product put online: a scheduled one is sold from its first day on, by itself. */
    private const PUT_ONLINE  = [CatalogProduct::PUBLISHED, CatalogProduct::SCHEDULED];

    /** The ways a product is sold that a cart takes: paid for, and delivered, as an order. */
    private const AT_CHECKOUT = [CatalogProduct::FIXED_PRICE, CatalogProduct::SUBSCRIPTION];

    /** An active item it sells. */
    public function sellsSomething(Workspace $workspace): bool
    {
        return $workspace->items()->where('is_active', true)->where('usage', '<>', Item::USAGE_PURCHASE)->exists();
    }

    public function hasRegister(Workspace $workspace): bool
    {
        return $this->has($workspace, 'pos_registers', [PosRegister::ACTIVE, PosRegister::MAINTENANCE]);
    }

    /** A storefront, live or still being made - an archived one is over. */
    public function hasStorefront(Workspace $workspace): bool
    {
        return $workspace->storefronts()->where('status', '<>', Storefront::ARCHIVED)->exists();
    }

    /** A storefront open to visitors, or closed to them for a while. */
    public function hasOpenedStorefront(Workspace $workspace): bool
    {
        return $workspace->storefronts()->whereIn('status', [Storefront::LIVE, Storefront::MAINTENANCE, Storefront::SUSPENDED])->exists();
    }

    public function hasPublishedProduct(Workspace $workspace): bool
    {
        return $this->has($workspace, 'catalog_products', self::PUT_ONLINE);
    }

    /** A payment method of its stores in use - or, of what it published, nothing sold at checkout: by quotation, or only shown. */
    public function hasStorePayment(Workspace $workspace): bool
    {
        return $workspace->ecommercePaymentMethods()->where('is_active', true)->exists()
            || ($this->hasPublishedProduct($workspace) && ! $this->soldAtCheckout($workspace)->exists());
    }

    /** A shipping method or a pickup location in use - or, of what it sells at checkout, nothing to deliver. */
    public function canDeliver(Workspace $workspace): bool
    {
        return DB::table('shipping_methods')->where('workspace_id', $workspace->id)->where('is_active', true)->exists()
            || DB::table('pickup_points')->where('workspace_id', $workspace->id)->where('is_active', true)->exists()
            || ($this->hasPublishedProduct($workspace)
                && ! $this->soldAtCheckout($workspace)->whereNotIn('items.type', [Item::TYPE_DIGITAL, Item::TYPE_SERVICE, Item::TYPE_GIFT_CARD])->exists());
    }

    /** A plan customers can be subscribed to, or could: made inactive, it takes no new ones, and those on it go on. */
    public function hasPlan(Workspace $workspace): bool
    {
        return $this->has($workspace, 'customer_plans', [CustomerPlan::ACTIVE, CustomerPlan::INACTIVE]);
    }

    /** Anything of Loyalty's in use: a programme - for referrals among them - a coupon or a gift card. */
    public function rewardsCustomers(Workspace $workspace): bool
    {
        return $this->has($workspace, 'loyalty_programmes', [LoyaltyProgramme::ACTIVE, LoyaltyProgramme::PAUSED])
            || $this->has($workspace, 'loyalty_referral_programmes', [LoyaltyReferralProgramme::ACTIVE, LoyaltyReferralProgramme::PAUSED])
            || $this->has($workspace, 'loyalty_coupons', [LoyaltyCoupon::ACTIVE])
            || $this->has($workspace, 'loyalty_gift_cards', [LoyaltyGiftCard::ACTIVE]);
    }

    /** What $workspace published for its customers to buy at checkout, with the items. */
    private function soldAtCheckout(Workspace $workspace): Builder
    {
        return DB::table('catalog_products')->join('items', 'items.id', '=', 'catalog_products.item_id')
            ->where('catalog_products.workspace_id', $workspace->id)
            ->whereIn('catalog_products.status', self::PUT_ONLINE)
            ->whereIn('catalog_products.sales_method', self::AT_CHECKOUT);
    }

    /** Whether $workspace has a row in $table in one of $statuses. */
    private function has(Workspace $workspace, string $table, array $statuses): bool
    {
        return DB::table($table)->where('workspace_id', $workspace->id)->whereIn('status', $statuses)->exists();
    }
}
