<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Marketing\SaveFeedbackTemplateRequest;
use App\Http\Resources\Marketing\FeedbackTemplateDetailsResource;
use App\Http\Resources\Marketing\FeedbackTemplateResource;
use App\Services\Api\Marketing\FeedbackTemplateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The feedback templates in Settings → Marketing, Loyalty and Engagement (Doc 21 section 21.31 - Phase I1a). */
class MarketingFeedbackTemplateController extends Controller
{
    public function __construct(
        protected FeedbackTemplateService $templateService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        try {
            return response()->json(['data' => FeedbackTemplateResource::collection($this->templateService->index($this->currentWorkspace($request)))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function show(Request $request, int $id): JsonResponse
    {
        try {
            return response()->json(['data' => new FeedbackTemplateDetailsResource($this->templateService->find($this->currentWorkspace($request), $id))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(SaveFeedbackTemplateRequest $request): JsonResponse
    {
        try {
            $template = $this->templateService->create($this->currentWorkspace($request), $request->user(), $request->validated());

            return response()->json(['message' => 'Feedback template added.', 'data' => new FeedbackTemplateResource($template)], 201);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function update(SaveFeedbackTemplateRequest $request, int $id): JsonResponse
    {
        try {
            $template = $this->templateService->update($this->currentWorkspace($request), $request->user(), $id, $request->validated());

            return response()->json(['message' => 'Feedback template saved.', 'data' => new FeedbackTemplateResource($template)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        try {
            $this->templateService->delete($this->currentWorkspace($request), $id);

            return response()->json(['message' => 'Feedback template deleted.']);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
