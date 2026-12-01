<?php

namespace App\Http\Resources\Ecommerce;

use App\Models\User\EcommerceReview;
use App\Models\User\StorefrontCustomer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A review shown on a product's page in the store (Doc 19 Phase I4a): its
 * rating, title and words as written, its writer by first name and initial
 * ("Karim R." - never their whole name or e-mail), Verified Purchase where
 * their account has a confirmed order of the product, and the day it was
 * written where the business is ($timezone) - a day alone, so the page shows
 * it alike as it is rendered on the server and in the browser. From Phase
 * I4b, for the $customer signed in: whether it is their own, and whether they
 * reported it.
 *
 * @property EcommerceReview $resource
 */
class StoreReviewResource extends JsonResource
{
    public function __construct(EcommerceReview $review, private string $timezone, private ?StorefrontCustomer $customer = null)
    {
        parent::__construct($review);
    }

    public function toArray(Request $request): array
    {
        $review = $this->resource;

        return [
            'id'       => $review->id,
            'rating'   => $review->rating,
            'title'    => $review->title,
            'body'     => $review->body,
            'name'     => $review->shownName(),
            'verified' => (bool) $review->verified_purchase,
            'on'       => $review->created_at?->copy()->setTimezone($this->timezone)->toDateString(),
            'own'      => $this->customer !== null && $review->storefront_customer_id === $this->customer->id,
            'reported' => (bool) $review->reported_by_you,
        ];
    }
}
