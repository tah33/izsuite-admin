<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Marketing\SaveFeedbackLinkRequest;
use App\Http\Resources\Marketing\FeedbackLinkResource;
use App\Services\Api\Marketing\FeedbackLinkService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The feedback templates' own links in Settings → Marketing, Loyalty and Engagement (Doc 21 section 21.29 - Phase I2a). */
class MarketingFeedbackLinkController extends Controller
{
    public function __construct(
        protected FeedbackLinkService $linkService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        try {
            return response()->json(['data' => FeedbackLinkResource::collection($this->linkService->index($this->currentWorkspace($request)))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(SaveFeedbackLinkRequest $request): JsonResponse
    {
        try {
            $link = $this->linkService->create($this->currentWorkspace($request), $request->user(), $request->validated());

            return response()->json(['message' => 'Feedback link added.', 'data' => new FeedbackLinkResource($link)], 201);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function update(SaveFeedbackLinkRequest $request, int $id): JsonResponse
    {
        try {
            $link = $this->linkService->update($this->currentWorkspace($request), $request->user(), $id, $request->validated());

            return response()->json(['message' => 'Feedback link saved.', 'data' => new FeedbackLinkResource($link)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        try {
            $this->linkService->delete($this->currentWorkspace($request), $id);

            return response()->json(['message' => 'Feedback link deleted.']);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
