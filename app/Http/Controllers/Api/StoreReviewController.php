<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Ecommerce\SubmitStoreReviewRequest;
use App\Http\Resources\Ecommerce\StoreOwnReviewResource;
use App\Http\Resources\Ecommerce\StoreReviewResource;
use App\Models\User\EcommerceReview;
use App\Models\User\User;
use App\Services\Api\Ecommerce\StorefrontReviews;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** A product's reviews on a storefront (Doc 19 Phase I4a): its published ones a page at a time, and one written by a customer signed in to their account. */
class StoreReviewController extends Controller
{
    public function __construct(
        protected StorefrontReviews $reviews,
    ) {}

    public function index(Request $request, string $code, string $slug): JsonResponse
    {
        try {
            ['reviews' => $page, 'timezone' => $timezone] = $this->reviews->published($code, $slug, $this->previewer($request));

            return response()->json([
                'data'       => array_map(fn (EcommerceReview $review) => new StoreReviewResource($review, $timezone), $page->items()),
                'pagination' => slim_pagination($page),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(SubmitStoreReviewRequest $request, string $code, string $slug): JsonResponse
    {
        try {
            $review = $this->reviews->write($code, $slug, $request->attributes->get('storeCustomer'), $request->validated());

            return response()->json([
                'message' => $review->status === EcommerceReview::PUBLISHED
                    ? 'Thank you: your review is published.'
                    : 'Thank you: your review will show here once the store has looked at it.',
                'data'    => new StoreOwnReviewResource($review),
            ], 201);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** Phase C4a: who asks to see the store's reviews as its team previews it - signed in, by the token sent - if anyone does. */
    private function previewer(Request $request): ?User
    {
        $user = $request->boolean('preview') ? $request->user('sanctum') : null;

        return $user instanceof User ? $user : null;
    }
}
