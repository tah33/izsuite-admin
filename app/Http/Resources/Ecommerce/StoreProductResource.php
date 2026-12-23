<?php

namespace App\Http\Resources\Ecommerce;

use App\Models\User\CatalogProduct;
use App\Models\User\CatalogProductVariant;
use App\Models\User\EcommerceReview;
use App\Models\User\WorkspaceFile;
use App\Services\Api\Ecommerce\StorefrontPlans;
use App\Services\Api\Ecommerce\StorefrontPricing;
use App\Services\Files\FileStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A product's page on a storefront (Doc 19 Phase C1): its words, brand and
 * category, how it sells, its availability and price as $terms show it
 * (StorefrontPricing), its pictures - its item's image first - and video
 * links, its attributes, and its options with the variants shown, each with
 * its values, SKU, price, availability and picture. Its SEO title and
 * description, else its title and short description. From Phase I4a, whether
 * the store takes reviews, and its signed-in customer's own review of it.
 *
 * @property CatalogProduct $resource
 */
class StoreProductResource extends JsonResource
{
    /** @param ?array{mine: ?EcommerceReview, average: ?string, count: int} $reviews Phase I4a: none while the store takes no reviews */
    public function __construct(CatalogProduct $product, private array $terms, private ?array $reviews = null)
    {
        parent::__construct($product);
    }

    public function toArray(Request $request): array
    {
        $item    = $this->item;
        $pricing = app(StorefrontPricing::class);
        $online  = $item->category?->catalogCategory;

        return [
            'title'             => $this->title,
            'slug'              => $this->slug,
            'short_description' => $this->short_description,
            'description'       => $this->description,
            'brand'             => $item->brand?->name,
            'category'          => $item->category ? ['name' => $item->category->name, 'slug' => $online?->slug] : null,
            'sku'               => $item->sku,
            'sales_method'      => $this->sales_method,
            // Doc 21 Phase H2k: a gift card - its code e-mailed once its order is paid in full.
            'gift_card'         => $item->isGiftCard(),
            'availability'      => $this->availability,
            'stock_quantity'    => $this->stock_quantity,
            'price'             => $pricing->priceOf($item, $this->terms),
            // Doc 20 Phase I4a: sold By Subscription, its plan as the store shows it - none while it is not sold.
            'plan'              => ($plan = app(StorefrontPlans::class)->shown($this->resource, $this->terms)) ? new StorePlanResource($plan, $item, $this->terms) : null,
            'images'            => collect([$item->image])->merge($this->pictures)->filter()->map(fn (WorkspaceFile $file) => $this->image($file))->values(),
            'video_urls'        => $this->video_urls ?? [],
            'attributes'        => $this->custom_attributes ?? [],
            'options'           => $this->variants->isNotEmpty() ? ($this->options ?? []) : [],
            'variants'          => $this->variants->map(fn (CatalogProductVariant $variant) => [
                'id'             => $variant->id,
                'option_values'  => $variant->option_values,
                'sku'            => $variant->item->sku,
                'price'          => $pricing->priceOf($variant->item, $this->terms),
                'availability'   => $variant->availability,
                'stock_quantity' => $variant->stock_quantity,
                'image'          => $variant->item->image ? $this->image($variant->item->image) : null,
            ])->values(),
            'seo'               => ['title' => $this->seo_title ?? $this->title, 'description' => $this->seo_description ?? $this->short_description],
            // Phase C6a: in its lists and search for anyone - else kept for its link, or (Phase E3) for signed-in
            // customers, or (Doc 21 Phase K2) for customer groups, and for no search engine.
            'listed'            => $this->visibility === CatalogProduct::VISIBLE_PUBLIC,
            // Phase I4a: none while the store takes no reviews; else the signed-in customer's own review of it, if any - and
            // (Phase I4b) its rating: the average of the reviews it shows, to one place (null with none), and their count.
            'reviews'           => $this->reviews === null ? null : [
                'mine'    => $this->reviews['mine'] ? new StoreOwnReviewResource($this->reviews['mine']) : null,
                'average' => $this->reviews['average'],
                'count'   => $this->reviews['count'],
            ],
        ];
    }

    /** @return array{url: string, thumbnail_url: ?string} */
    private function image(WorkspaceFile $file): array
    {
        $storage = app(FileStorage::class);

        return ['url' => $storage->url($file), 'thumbnail_url' => $storage->url($file, true)];
    }
}
