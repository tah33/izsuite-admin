<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Loyalty\ListLoyaltyReferralsRequest;
use App\Http\Requests\Api\Loyalty\RuleOutLoyaltyReferralRequest;
use App\Http\Resources\Loyalty\LoyaltyReferralDetailsResource;
use App\Http\Resources\Loyalty\LoyaltyReferralResource;
use App\Services\Api\Loyalty\LoyaltyReferralReview;
use App\Services\Api\Loyalty\LoyaltyReferrerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Doc 21 Phase H3a: the referrals - new customers' first sales carrying a
 * referrer's code (21.28). Phase H3c: one looked at, and - held for review -
 * approved, or ruled out.
 */
class LoyaltyReferralController extends Controller
{
    public function __construct(
        protected LoyaltyReferrerService $referrerService,
        protected LoyaltyReferralReview $review,
    ) {}

    public function index(ListLoyaltyReferralsRequest $request): JsonResponse
    {
        try {
            $page = $this->referrerService->referrals($this->currentWorkspace($request), $request->validated());

            return response()->json([
                'data'       => LoyaltyReferralResource::collection($page->items()),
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
            return response()->json(['data' => LoyaltyReferralDetailsResource::make($this->review->find($this->currentWorkspace($request), $id))]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        try {
            $referral = $this->review->approve($this->currentWorkspace($request), $request->user(), $id);

            return response()->json(['message' => 'The referral is approved and its rewards are given.', 'data' => LoyaltyReferralDetailsResource::make($referral)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function ruleOut(RuleOutLoyaltyReferralRequest $request, int $id): JsonResponse
    {
        try {
            $referral = $this->review->ruleOut($this->currentWorkspace($request), $request->user(), $id, $request->validated('reason'));

            return response()->json(['message' => 'The referral is ruled out.', 'data' => LoyaltyReferralDetailsResource::make($referral)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
