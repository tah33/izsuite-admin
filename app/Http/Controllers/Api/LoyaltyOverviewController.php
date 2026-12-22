<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Loyalty\LoyaltyOverviewRequest;
use App\Http\Resources\Loyalty\LoyaltyOverviewOptionsResource;
use App\Http\Resources\Loyalty\LoyaltyOverviewResource;
use App\Services\Api\Loyalty\LoyaltyOverviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Loyalty's Overview (Doc 21 section 21.4 - Phase I3a): its members, points, coupons and referrals, now and in a period, and what they are narrowed to. */
class LoyaltyOverviewController extends Controller
{
    public function __construct(
        protected LoyaltyOverviewService $overviewService,
    ) {}

    public function show(LoyaltyOverviewRequest $request): JsonResponse
    {
        try {
            return response()->json(['data' => new LoyaltyOverviewResource($this->overviewService->overview($this->currentWorkspace($request), $request->validated()))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function options(Request $request): JsonResponse
    {
        try {
            return response()->json(['data' => new LoyaltyOverviewOptionsResource($this->overviewService->options($this->currentWorkspace($request)))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
