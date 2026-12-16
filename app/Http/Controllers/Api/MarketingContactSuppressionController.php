<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Marketing\AddSuppressionRequest;
use App\Http\Requests\Api\Marketing\RemoveSuppressionRequest;
use App\Http\Resources\Crm\MarketingConsentsResource;
use App\Services\Api\Marketing\MarketingSuppressionService;
use Illuminate\Http\JsonResponse;

/**
 * A contact put on the suppression list from their page, or taken off it
 * (Doc 21 Phase A2a): each answers with the contact's consent again, as
 * its card shows it.
 */
class MarketingContactSuppressionController extends Controller
{
    public function __construct(
        protected MarketingSuppressionService $suppressionService,
    ) {}

    public function store(AddSuppressionRequest $request, int $id): JsonResponse
    {
        try {
            $consent = $this->suppressionService->addForContact($this->currentWorkspace($request), $request->user(), $id, $request->validated());

            return response()->json(['message' => 'Added to the suppression list.', 'data' => new MarketingConsentsResource($consent)], 201);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function remove(RemoveSuppressionRequest $request, int $id, int $suppressionId): JsonResponse
    {
        try {
            $consent = $this->suppressionService->removeForContact($this->currentWorkspace($request), $request->user(), $id, $suppressionId, $request->validated('reason'));

            return response()->json(['message' => 'Taken off the suppression list.', 'data' => new MarketingConsentsResource($consent)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
