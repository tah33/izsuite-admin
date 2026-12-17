<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Loyalty\SaveLoyaltyTierRequest;
use App\Http\Resources\Loyalty\LoyaltyTierResource;
use App\Services\Api\Loyalty\LoyaltyTierService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A loyalty programme's tiers (Doc 21 Phase F3a, 21.25): listed under View
 * Loyalty, added, changed and deleted under Manage Loyalty Programmes.
 */
class LoyaltyTierController extends Controller
{
    public function __construct(
        protected LoyaltyTierService $tierService,
    ) {}

    /** Programme $id's tiers, the first level first. */
    public function index(Request $request, int $id): JsonResponse
    {
        try {
            $tiers = $this->tierService->list($this->currentWorkspace($request), $id);

            return response()->json(['data' => LoyaltyTierResource::collection($tiers)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(SaveLoyaltyTierRequest $request, int $id): JsonResponse
    {
        try {
            $tier = $this->tierService->create($this->currentWorkspace($request), $request->user(), $id, $request->validated());

            return response()->json(['message' => 'Tier added.', 'data' => new LoyaltyTierResource($tier)], 201);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function update(SaveLoyaltyTierRequest $request, int $id): JsonResponse
    {
        try {
            $tier = $this->tierService->update($this->currentWorkspace($request), $request->user(), $id, $request->validated());

            return response()->json(['message' => 'Tier saved.', 'data' => new LoyaltyTierResource($tier)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        try {
            $this->tierService->delete($this->currentWorkspace($request), $id);

            return response()->json(['message' => 'Tier deleted.']);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
