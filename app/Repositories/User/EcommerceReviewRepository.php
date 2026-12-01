<?php

namespace App\Repositories\User;

use App\Models\User\CatalogProduct;
use App\Models\User\EcommerceOrder;
use App\Models\User\EcommerceOrderLine;
use App\Models\User\EcommerceReview;
use App\Models\User\Storefront;
use App\Models\User\StorefrontCustomer;
use App\Models\User\Workspace;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Product reviews (Doc 19 section 19.34 - Phase I4a): one written on a
 * storefront, an account's own review of a product, a product's published
 * reviews a page at a time, and the business's at a member's locations (by
 * their storefront's) - each read with whether its writer's account has a
 * confirmed order of the product, not cancelled: its Verified Purchase.
 */
class EcommerceReviewRepository
{
    /**
     * Written on $storefront of $product, so its business is never read from
     * $data - or none, when its account reviewed the product already (one
     * each, as its unique key keeps it even between two at once).
     */
    public function create(Storefront $storefront, CatalogProduct $product, array $data): ?EcommerceReview
    {
        $review = new EcommerceReview(['storefront_id' => $storefront->id, 'catalog_product_id' => $product->id, ...$data]);
        $review->workspace_id = $storefront->workspace_id;

        try {
            $review->save();
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        return $review;
    }

    public function update(EcommerceReview $review, array $data): EcommerceReview
    {
        $review->update($data);

        return $review;
    }

    /** $customer's own review of $product, whatever its status - or none. */
    public function ofCustomer(CatalogProduct $product, StorefrontCustomer $customer): ?EcommerceReview
    {
        return EcommerceReview::query()->where('catalog_product_id', $product->id)->where('storefront_customer_id', $customer->id)->first();
    }

    /** $product's published reviews, the newest first, each with its Verified Purchase. */
    public function publishedOf(CatalogProduct $product, int $perPage): LengthAwarePaginator
    {
        return $this->withVerified(EcommerceReview::query()->where('catalog_product_id', $product->id)->where('status', EcommerceReview::PUBLISHED))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /**
     * The Reviews page - the business's reviews at $locationIds (any, when
     * null), the newest first, by status, rating and storefront, or its
     * product's title, its writer's name or e-mail or its words searched for
     * - each with its product's title and its storefront's name.
     */
    public function paginateFor(Workspace $workspace, ?array $locationIds, array $filters, int $perPage): LengthAwarePaginator
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $like   = '%'.addcslashes($search, '%_\\').'%';

        return $this->withVerified($this->at($workspace, $locationIds))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
            ->when($filters['rating'] ?? null, fn (Builder $query, int|string $rating) => $query->where('rating', (int) $rating))
            ->when($filters['storefront_id'] ?? null, fn (Builder $query, int|string $id) => $query->where('storefront_id', (int) $id))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('customer_name', 'like', $like)
                ->orWhere('customer_email', 'like', mb_strtolower($like))
                ->orWhere('title', 'like', $like)
                ->orWhere('body', 'like', $like)
                ->orWhereHas('product', fn (Builder $product) => $product->where('title', 'like', $like))))
            ->with(['product:id,title', 'storefront:id,name'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /** $workspace's review $id at $locationIds (any, when null), with what its View shows - or none. */
    public function findFor(Workspace $workspace, int $id, ?array $locationIds): ?EcommerceReview
    {
        return $this->withVerified($this->at($workspace, $locationIds))
            ->with(['product:id,title,item_id', 'storefront:id,name', 'moderator:id,first_name,last_name'])
            ->find($id);
    }

    /** $workspace's review $id at $locationIds (any, when null), locked so it is moderated once at a time, with its product - or none. */
    public function forModerating(Workspace $workspace, int $id, ?array $locationIds): ?EcommerceReview
    {
        return $this->at($workspace, $locationIds)->lockForUpdate()->with('product:id,title')->find($id);
    }

    /**
     * $reviews with verified_purchase: 1 where its writer's account has a
     * confirmed order of its product, not cancelled - read now, so an order
     * cancelled since takes it away - else null.
     */
    private function withVerified(Builder $reviews): Builder
    {
        return $reviews->addSelect(['verified_purchase' => EcommerceOrderLine::query()
            ->selectRaw('1')
            ->join('ecommerce_orders', 'ecommerce_orders.id', '=', 'ecommerce_order_lines.ecommerce_order_id')
            ->whereColumn('ecommerce_orders.storefront_customer_id', 'ecommerce_reviews.storefront_customer_id')
            ->whereColumn('ecommerce_order_lines.catalog_product_id', 'ecommerce_reviews.catalog_product_id')
            ->where('ecommerce_order_lines.kind', EcommerceOrderLine::PRODUCT)
            ->whereNotNull('ecommerce_orders.confirmed_at')
            ->where('ecommerce_orders.status', '!=', EcommerceOrder::CANCELLED)
            ->limit(1),
        ]);
    }

    /** The business's reviews, kept to those written on a storefront at $locationIds when given. */
    private function at(Workspace $workspace, ?array $locationIds): Builder
    {
        return EcommerceReview::query()
            ->where('ecommerce_reviews.workspace_id', $workspace->id)
            ->when($locationIds !== null, fn (Builder $query) => $query->whereIn('ecommerce_reviews.storefront_id', Storefront::query()->select('id')->where('workspace_id', $workspace->id)->whereIn('location_id', $locationIds)));
    }
}
