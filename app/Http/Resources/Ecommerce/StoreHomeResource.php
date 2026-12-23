<?php

namespace App\Http\Resources\Ecommerce;

use App\Models\User\CatalogCategory;
use App\Models\User\CatalogCollection;
use App\Models\User\CatalogProduct;
use App\Services\Files\FileStorage;
use App\Support\StorefrontTheme;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A storefront's home page (Doc 19 Phase C4b): its sections in their order,
 * each with what it shows - a banner's picture, heading, line, button and
 * where it goes; collections as their tiles; the menu's categories; products
 * as their cards, with the collection they are from; and text. The headings
 * and the button it starts with are in the visitor's language (section 19.4).
 */
class StoreHomeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $terms   = $this->resource['terms'];
        $storage = app(FileStorage::class);

        return [
            'sections' => array_map(fn (array $section) => match ($section['type']) {
                'banner'      => [
                    'type'      => 'banner',
                    'image_url' => $section['picture'] ? $storage->url($section['picture']) : null,
                    'heading'   => $section['heading'],
                    'text'      => $section['text'],
                    'button'    => $this->spoken($section['button']),
                    'link'      => $section['link'],
                ],
                'collections' => [
                    'type'        => 'collections',
                    'heading'     => $this->spoken($section['heading']),
                    'collections' => $section['collections']->map(fn (CatalogCollection $collection) => (new StoreCollectionResource($collection))->resolve($request))->values(),
                ],
                'categories'  => [
                    'type'       => 'categories',
                    'heading'    => $this->spoken($section['heading']),
                    'categories' => $section['categories']->map(fn (CatalogCategory $online) => ['name' => $online->category->name, 'slug' => $online->slug])->values(),
                ],
                'products'    => [
                    'type'       => 'products',
                    'heading'    => $this->spoken($section['heading']),
                    'collection' => $section['collection']?->slug,
                    'products'   => array_map(fn (CatalogProduct $product) => (new StoreProductCardResource($product, $terms))->resolve($request), $section['products']),
                ],
                'text'        => ['type' => 'text', 'heading' => $section['heading'], 'body' => $section['body']],
            }, $this->resource['sections']),
        ];
    }

    private function spoken(?string $words): ?string
    {
        $own = array_search($words, StorefrontTheme::HOME_WORDS, true);

        return $own === false ? $words : __(StorefrontTheme::HOME_WORDS[$own]);
    }
}
