<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Marketing\ListAudiencesRequest;
use App\Http\Requests\Api\Marketing\SaveAudienceFiltersRequest;
use App\Http\Requests\Api\Marketing\SaveAudienceRequest;
use App\Http\Resources\Marketing\AudienceFilterOptionsResource;
use App\Http\Resources\Marketing\AudiencePreviewResource;
use App\Http\Resources\Marketing\AudienceResource;
use App\Services\Api\Marketing\AudienceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Marketing's audiences (Doc 21 Phases B2a and B2b): listed, seen and
 * previewed with View Marketing; added, renamed, given rules - a dynamic
 * one's - and deleted under Manage Audiences.
 */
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

            return response()->json(['data' => AudienceResource::detailed($audience)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(SaveAudienceRequest $request): JsonResponse
    {
        try {
            $audience = $this->audienceService->create($this->currentWorkspace($request), $request->user(), $request->validated());

            return response()->json(['message' => 'Audience added.', 'data' => AudienceResource::detailed($audience)], 201);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function update(SaveAudienceRequest $request, int $id): JsonResponse
    {
        try {
            $audience = $this->audienceService->update($this->currentWorkspace($request), $id, $request->validated());

            return response()->json(['message' => 'Audience saved.', 'data' => AudienceResource::detailed($audience)]);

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

    /** Phase B2b: a dynamic audience's rules saved - none, {}, missing from the validated data. */
    public function filters(SaveAudienceFiltersRequest $request, int $id): JsonResponse
    {
        try {
            $audience =$this->audienceService->saveFilters($this->currentWorkspace($request), $id, $request->validated('filters') ?? []);

            return response()->json(['message' => 'Rules saved.', 'data' => AudienceResource::detailed($audience)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** Phase B2b: what the rules pick from that is the business's own. */
    public function filterOptions(Request $request): JsonResponse
    {
        try {
            $options = $this->audienceService->filterOptions($this->currentWorkspace($request));

            return response()->json(['data' => new AudienceFilterOptionsResource($options)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
