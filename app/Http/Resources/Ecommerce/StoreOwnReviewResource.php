<?php

namespace App\Http\Resources\Ecommerce;

use App\Models\User\EcommerceReview;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A customer's own review of a product, as they see it on its page (Doc 19
 * Phase I4a): what they wrote, and where it stands - waiting, published,
 * rejected or archived - with the business's reason once rejected.
 *
 * @property EcommerceReview $resource
 */
class StoreOwnReviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $review = $this->resource;

        return [
            'rating'    => $review->rating,
            'title'     => $review->title,
            'body'      => $review->body,
            // Phase I4b: a reported one is published as far as its writer is told - the reports are the business's.
            'status'    => $review->status === EcommerceReview::REPORTED ? EcommerceReview::PUBLISHED : $review->status,
            'rejection' => $review->status === EcommerceReview::REJECTED ? $review->rejection_reason : null,
        ];
    }
}
