<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Marketing\AskForFeedbackRequest;
use App\Http\Requests\Api\Marketing\ListFeedbackRequestsRequest;
use App\Http\Resources\Marketing\FeedbackOfferResource;
use App\Http\Resources\Marketing\FeedbackRequestResource;
use App\Services\Api\Marketing\FeedbackRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Customers asked for feedback (Doc 21 section 21.29 - Phase I1a): the requests, one made, sent again or cancelled. */
class MarketingFeedbackRequestController extends Controller
{
    public function __construct(
        protected FeedbackRequestService $requestService,
    ) {}

    public function index(ListFeedbackRequestsRequest $request): JsonResponse
    {
        try {
            $page = $this->requestService->page($this->currentWorkspace($request), $request->validated());

            return response()->json([
                'data'       => FeedbackRequestResource::collection($page->items()),
                'pagination' => slim_pagination($page),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** What contact $id can be asked: the templates, and what about. */
    public function offer(Request $request, int $id): JsonResponse
    {
        try {
            return response()->json(['data' => new FeedbackOfferResource($this->requestService->offer($this->currentWorkspace($request), $id))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(AskForFeedbackRequest $request): JsonResponse
    {
        try {
            $asked = $this->requestService->ask($this->currentWorkspace($request), $request->user(), $request->validated());

            return response()->json(['message' => "The request to {$asked->contact->name} is on its way.", 'data' => new FeedbackRequestResource($asked)], 201);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function sendAgain(Request $request, int $id): JsonResponse
    {
        try {
            $asked = $this->requestService->sendAgain($this->currentWorkspace($request), $id);

            return response()->json(['message' => "The request to {$asked->contact->name} is on its way again.", 'data' => new FeedbackRequestResource($asked)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        try {
            return response()->json(['message' => 'Request cancelled.', 'data' => new FeedbackRequestResource($this->requestService->cancel($this->currentWorkspace($request), $id))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
