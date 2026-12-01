<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Ecommerce\ListEcommerceReviewsRequest;
use App\Http\Requests\Api\Ecommerce\RejectEcommerceReviewRequest;
use App\Http\Resources\Ecommerce\EcommerceReviewListResource;
use App\Http\Resources\Ecommerce\EcommerceReviewResource;
use App\Services\Api\Ecommerce\EcommerceReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The business's product reviews (Doc 19 Phase I4a), under Moderate Reviews: the Reviews page and one review whole, each published, rejected with why, or archived - and (Phase I4b) a reported one kept. */
class EcommerceReviewController extends Controller
{
    public function __construct(
        protected EcommerceReviewService $reviews,
    ) {}

    public function index(ListEcommerceReviewsRequest $request): JsonResponse
    {
        try {
            $page = $this->reviews->list($this->currentWorkspace($request), $request->validated(), requested_per_page());

            return response()->json(['data' => EcommerceReviewListResource::collection($page->items()), 'pagination' => slim_pagination($page)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function show(Request $request, int $id): JsonResponse
    {
        try {
            return response()->json(['data' => new EcommerceReviewResource($this->reviews->find($this->currentWorkspace($request), $id))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function publish(Request $request, int $id): JsonResponse
    {
        try {
            $review = $this->reviews->publish($this->currentWorkspace($request), $request->user(), $id);

            return response()->json(['message' => 'Review published: it shows on the product\'s page.', 'data' => new EcommerceReviewResource($review)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function reject(RejectEcommerceReviewRequest $request, int $id): JsonResponse
    {
        try {
            $review = $this->reviews->reject($this->currentWorkspace($request), $request->user(), $id, $request->validated('reason'));

            return response()->json(['message' => 'Review rejected: its writer sees why on the product\'s page.', 'data' => new EcommerceReviewResource($review)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** Phase I4b: a reported review kept on its product's page, its reports answered. */
    public function keep(Request $request, int $id): JsonResponse
    {
        try {
            $review = $this->reviews->keep($this->currentWorkspace($request), $request->user(), $id);

            return response()->json(['message' => 'Review kept: it stays on the product\'s page, and its reports are answered.', 'data' => new EcommerceReviewResource($review)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function archive(Request $request, int $id): JsonResponse
    {
        try {
            $review = $this->reviews->archive($this->currentWorkspace($request), $request->user(), $id);

            return response()->json(['message' => 'Review archived: it no longer shows on the product\'s page.', 'data' => new EcommerceReviewResource($review)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
