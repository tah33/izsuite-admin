<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Loyalty\ListLoyaltyReferralsRequest;
use App\Http\Resources\Loyalty\LoyaltyReferralResource;
use App\Services\Api\Loyalty\LoyaltyReferrerService;
use Illuminate\Http\JsonResponse;

/** Doc 21 Phase H3a: the referrals - new customers' first sales carrying a referrer's code (21.28). */
class LoyaltyReferralController extends Controller
{
    public function __construct(
        protected LoyaltyReferrerService $referrerService,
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
}
