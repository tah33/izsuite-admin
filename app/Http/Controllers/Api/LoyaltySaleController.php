<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Loyalty\LoyaltySalePointsResource;
use App\Services\Api\Loyalty\LoyaltySaleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A sale's loyalty points (Doc 21 Phase F2d): read on its invoice's page with
 * View Loyalty - while Loyalty is on, or off with records kept.
 */
class LoyaltySaleController extends Controller
{
    public function __construct(
        protected LoyaltySaleService $saleService,
    ) {}

    /** Invoice $id's points, each membership's that earned from it. */
    public function show(Request $request, int $id): JsonResponse
    {
        try {
            $points = $this->saleService->pointsOf($this->currentWorkspace($request), $id);

            return response()->json(['data' => LoyaltySalePointsResource::collection($points)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
