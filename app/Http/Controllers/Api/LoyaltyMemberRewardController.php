<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Loyalty\ListLoyaltyMemberRewardsRequest;
use App\Http\Requests\Api\Loyalty\RedeemLoyaltyRewardRequest;
use App\Http\Resources\Loyalty\LoyaltyRewardRedemptionResource;
use App\Services\Api\Loyalty\LoyaltyMemberRewardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A member's rewards (Doc 21 Phase G4a, 21.24): listed under View Loyalty,
 * redeemed and cancelled under Redeem Points Manually.
 */
class LoyaltyMemberRewardController extends Controller
{
    public function __construct(
        protected LoyaltyMemberRewardService $memberRewardService,
    ) {}

    /** Member $id's rewards redeemed, the latest first. */
    public function index(ListLoyaltyMemberRewardsRequest $request, int $id): JsonResponse
    {
        try {
            $page = $this->memberRewardService->list($this->currentWorkspace($request), $id, (int) ($request->validated('page') ?? 1));

            return response()->json([
                'data'       => LoyaltyRewardRedemptionResource::collection($page->items()),
                'pagination' => slim_pagination($page),
            ]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(RedeemLoyaltyRewardRequest $request, int $id): JsonResponse
    {
        try {
            $redemption = $this->memberRewardService->redeem($this->currentWorkspace($request), $request->user(), $id, (int) $request->validated('reward_id'));

            return response()->json(['message' => 'Reward redeemed.', 'data' => new LoyaltyRewardRedemptionResource($redemption)], 201);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function cancel(Request $request, int $id, int $redemptionId): JsonResponse
    {
        try {
            $redemption = $this->memberRewardService->cancel($this->currentWorkspace($request), $request->user(), $id, $redemptionId);

            return response()->json(['message' => 'Reward cancelled: its points are given back.', 'data' => new LoyaltyRewardRedemptionResource($redemption)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
