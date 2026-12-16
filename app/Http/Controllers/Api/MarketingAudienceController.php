<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Marketing\ListAudiencesRequest;
use App\Http\Requests\Api\Marketing\SaveAudienceRequest;
use App\Http\Resources\Marketing\AudiencePreviewResource;
use App\Http\Resources\Marketing\AudienceResource;
use App\Services\Api\Marketing\AudienceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Marketing's audiences (Doc 21 Phase B2a): listed, seen and previewed with View Marketing; added, renamed and deleted under Manage Audiences. */
class MarketingAudienceController extends Controller
{
    public function __construct(
        protected AudienceService $audienceService,
    ) {}

    public function index(ListAudiencesRequest $request): JsonResponse
    {
        try {
            $page = $this->audienceService->list($this->currentWorkspace($request), $request->validated());

            return response()->json([
                'data'       => AudienceResource::collection($page->items()),
                'pagination' => slim_pagination($page),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function show(Request $request, int $id): JsonResponse
    {
        try {
            $audience = $this->audienceService->find($this->currentWorkspace($request), $id);

            return response()->json(['data' => new AudienceResource($audience)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(SaveAudienceRequest $request): JsonResponse
    {
        try {
            $audience = $this->audienceService->create($this->currentWorkspace($request), $request->user(), $request->validated());

            return response()->json(['message' => 'Audience added.', 'data' => new AudienceResource($audience)], 201);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function update(SaveAudienceRequest $request, int $id): JsonResponse
    {
        try {
            $audience = $this->audienceService->update($this->currentWorkspace($request), $id, $request->validated());

            return response()->json(['message' => 'Audience saved.', 'data' => new AudienceResource($audience)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        try {
            $this->audienceService->delete($this->currentWorkspace($request), $id);

            return response()->json(['message' => 'Audience deleted. Its contacts stay as they were.']);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function preview(Request $request, int $id): JsonResponse
    {
        try {
            $preview = $this->audienceService->preview($this->currentWorkspace($request), $id);

            return response()->json(['data' => new AudiencePreviewResource($preview)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
