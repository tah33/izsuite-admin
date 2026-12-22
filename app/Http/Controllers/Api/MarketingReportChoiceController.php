<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Reports\MarketingReportChoicesResource;
use App\Services\Api\Reports\MarketingReportChoiceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The campaigns and journeys Marketing's reports can be narrowed to (Doc 21 Phase J1). */
class MarketingReportChoiceController extends Controller
{
    public function __construct(
        protected MarketingReportChoiceService $choices,
    ) {}

    public function index(Request $request): JsonResponse
    {
        try {
            return response()->json(['data' => new MarketingReportChoicesResource($this->choices->choices($this->currentWorkspace($request)))]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
