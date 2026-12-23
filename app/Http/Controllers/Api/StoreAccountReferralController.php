<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Ecommerce\StoreReferralResource;
use App\Services\Api\Ecommerce\StorefrontReferrals;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** A signed-in storefront customer's referral page (Doc 21 Phase H3a): their own code and link, and the programme taking referrals - their code made by them. */
class StoreAccountReferralController extends Controller
{
    public function __construct(
        protected StorefrontReferrals $referrals,
    ) {}

    public function show(Request $request): JsonResponse
    {
        try {
            return response()->json(['data' => new StoreReferralResource($this->referrals->account($request->attributes->get('storeCustomer')))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(Request $request): JsonResponse
    {
        try {
            $page = $this->referrals->make($request->attributes->get('storeCustomer'));

            return response()->json(['message' => __('Your referral code is ready.'), 'data' => new StoreReferralResource($page)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
