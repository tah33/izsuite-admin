<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Loyalty\SaveLoyaltyRewardRequest;
use App\Http\Resources\Loyalty\LoyaltyRewardResource;
use App\Services\Api\Loyalty\LoyaltyRewardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A loyalty programme's rewards (Doc 21 Phase G4a, 21.24): listed under View
 * Loyalty, added, changed and deleted under Manage Loyalty Programmes.
 */
class LoyaltyRewardController extends Controller
{
    public function __construct(
        protected LoyaltyRewardService $rewardService,
    ) {}

    /** Programme $id's rewards, the fewest points first. */
    public function index(Request $request, int $id): JsonResponse
    {
        try {
            $rewards = $this->rewardService->list($this->currentWorkspace($request), $id);

            return response()->json(['data' => LoyaltyRewardResource::collection($rewards)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(SaveLoyaltyRewardRequest $request, int $id): JsonResponse
    {
        try {
            $reward = $this->rewardService->create($this->currentWorkspace($request), $request->user(), $id, $request->validated());

            return response()->json(['message' => 'Reward added.', 'data' => new LoyaltyRewardResource($reward)], 201);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function update(SaveLoyaltyRewardRequest $request, int $id): JsonResponse
    {
        try {
            $reward = $this->rewardService->update($this->currentWorkspace($request), $request->user(), $id, $request->validated());

            return response()->json(['message' => 'Reward saved.', 'data' => new LoyaltyRewardResource($reward)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        try {
            $this->rewardService->delete($this->currentWorkspace($request), $id);

            return response()->json(['message' => 'Reward deleted.']);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
