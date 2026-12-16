<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Marketing\MarketingOverviewResource;
use App\Services\Api\Marketing\MarketingOverviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Marketing's Overview (Doc 21 section 21.4 - Phase A1): its marketing contacts, by channel and status. */
class MarketingOverviewController extends Controller
{
    public function __construct(
        protected MarketingOverviewService $overviewService,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        try {
            return response()->json(['data' => new MarketingOverviewResource($this->overviewService->show($this->currentWorkspace($request)))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
