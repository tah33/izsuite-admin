<?php

namespace App\Http\Resources\Ecommerce;

use App\Models\User\EcommerceReview;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

/**
 * A product review as the Reviews page lists it (Doc 19 Phase I4a): its
 * product, rating and title, the start of its words, its writer, Verified
 * Purchase, its storefront, when it was written, where it stands and what
 * held it back - and (Phase I4b) how many reports wait for an answer. The
 * whole review comes from its own address.
 *
 * @property EcommerceReview $resource
 */
class EcommerceReviewListResource extends JsonResource
{
    /** How much of its words the list shows. */
    private const EXCERPT = 140;

    public function toArray(Request $request): array
    {
        $review = $this->resource;

        return [
            'id'         => $review->id,
            'product'    => $review->product?->title,
            'rating'     => $review->rating,
            'title'      => $review->title,
            'excerpt'    => Str::limit($review->body, self::EXCERPT),
            'customer'   => ['name' => $review->customer_name, 'email' => $review->customer_email],
            'verified'   => (bool) $review->verified_purchase,
            'storefront' => $review->storefront?->name,
            'held_for'   => $review->held_for,
            'status'     => $review->status,
            // Phase I4b: its reports not answered yet.
            'reports'    => (int) $review->open_reports,
            'at'         => $review->created_at?->toIso8601String(),
        ];
    }
}
