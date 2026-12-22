<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Reports\LoyaltyReportChoicesResource;
use App\Services\Api\Reports\LoyaltyReportChoiceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The programmes Loyalty's reports can be narrowed to (Doc 21 Phase J3a). */
class LoyaltyReportChoiceController extends Controller
{
    public function __construct(
        protected LoyaltyReportChoiceService $choices,
    ) {}

    public function index(Request $request): JsonResponse
    {
        try {
            return response()->json(['data' => new LoyaltyReportChoicesResource($this->choices->choices($this->currentWorkspace($request)))]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
