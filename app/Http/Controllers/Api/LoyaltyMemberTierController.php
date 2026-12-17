<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Loyalty\ListLoyaltyTierChangesRequest;
use App\Http\Requests\Api\Loyalty\SetLoyaltyMemberTierRequest;
use App\Http\Resources\Loyalty\LoyaltyMemberResource;
use App\Http\Resources\Loyalty\LoyaltyTierChangeResource;
use App\Services\Api\Loyalty\LoyaltyMemberTierService;
use Illuminate\Http\JsonResponse;

/**
 * A loyalty member's tier (Doc 21 Phase F3a, 21.25): its changes read under
 * View Loyalty; set by hand, with a reason, under Manage Loyalty Members.
 */
class LoyaltyMemberTierController extends Controller
{
    public function __construct(
        protected LoyaltyMemberTierService $memberTierService,
    ) {}

    /** A page of the member's tier changes, the latest first. */
    public function changes(ListLoyaltyTierChangesRequest $request, int $id): JsonResponse
    {
        try {
            $page = $this->memberTierService->changes($this->currentWorkspace($request), $id, (int) ($request->validated('page') ?? 1));

            return response()->json([
                'data'       => LoyaltyTierChangeResource::collection($page->items()),
                'pagination' => slim_pagination($page),
            ]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function update(SetLoyaltyMemberTierRequest $request, int $id): JsonResponse
    {
        try {
            $details = $this->memberTierService->set($this->currentWorkspace($request), $request->user(), $id, (int) $request->validated('tier_id'), $request->validated('reason'));

            return response()->json(['message' => 'Tier set.', 'data' => LoyaltyMemberResource::detailed($details)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
