<?php

namespace App\Http\Resources\Ecommerce;

use App\Models\User\EcommerceReview;
use App\Models\User\EcommerceReviewReport;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A product review whole, as its View shows it (Doc 19 Phase I4a): its
 * product and its catalog item, the storefront it was written on, its
 * rating, title and words as written, its writer and Verified Purchase,
 * when, where it stands and what held it back, and who moderated it last and
 * when - with the reason, once rejected.
 *
 * @property EcommerceReview $resource
 */
class EcommerceReviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $review    = $this->resource;
        $product   = $review->product;
        $moderator = $review->moderator;

        return [
            'id'         => $review->id,
            'product'    => $product ? ['title' => $product->title, 'item_id' => $product->item_id] : null,
            'storefront' => $review->storefront?->name,
            'rating'     => $review->rating,
            'title'      => $review->title,
            'body'       => $review->body,
            'customer'   => ['name' => $review->customer_name, 'email' => $review->customer_email],
            'verified'   => (bool) $review->verified_purchase,
            'at'         => $review->created_at?->toIso8601String(),
            'status'     => $review->status,
            'held_for'   => $review->held_for,
            'rejection'  => $review->status === EcommerceReview::REJECTED ? $review->rejection_reason : null,
            'moderated'  => $review->moderated_at ? [
                'at' => $review->moderated_at->toIso8601String(),
                'by' => $moderator ? trim("{$moderator->first_name} {$moderator->last_name}") : null,
            ] : null,
            // Phase I4b: its reports not answered yet, the newest first - why, their comments, who and when.
            'reports'    => $review->reports->map(fn (EcommerceReviewReport $report) => [
                'reason'   => $report->reason,
                'comments' => $report->comments,
                'by'       => $report->customerAccount?->name,
                'at'       => $report->created_at?->toIso8601String(),
            ])->values(),
        ];
    }
}
