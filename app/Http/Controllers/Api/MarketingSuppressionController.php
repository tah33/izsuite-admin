<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Marketing\AddSuppressionRequest;
use App\Http\Requests\Api\Marketing\ListSuppressionsRequest;
use App\Http\Requests\Api\Marketing\RemoveSuppressionRequest;
use App\Http\Resources\Marketing\MarketingSuppressionResource;
use App\Services\Api\Marketing\MarketingSuppressionService;
use Illuminate\Http\JsonResponse;

/** The suppression list in Settings → Marketing, Loyalty and Engagement (Doc 21 section 21.7 - Phase A2a). */
class MarketingSuppressionController extends Controller
{
    public function __construct(
        protected MarketingSuppressionService $suppressionService,
    ) {}

    public function index(ListSuppressionsRequest $request): JsonResponse
    {
        try {
            $page = $this->suppressionService->page($this->currentWorkspace($request), $request->validated());

            return response()->json([
                'data'       => MarketingSuppressionResource::collection($page->items()),
                'pagination' => slim_pagination($page),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(AddSuppressionRequest $request): JsonResponse
    {
        try {
            $suppression = $this->suppressionService->add($this->currentWorkspace($request), $request->user(), $request->validated());

            return response()->json(['message' => 'Added to the suppression list.', 'data' => new MarketingSuppressionResource($suppression)], 201);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function remove(RemoveSuppressionRequest $request, int $id): JsonResponse
    {
        try {
            $suppression = $this->suppressionService->remove($this->currentWorkspace($request), $request->user(), $id, $request->validated('reason'));

            return response()->json(['message' => 'Taken off the suppression list.', 'data' => new MarketingSuppressionResource($suppression)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
