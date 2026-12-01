<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Reports\EcommerceReportChoicesResource;
use App\Services\Api\Reports\EcommerceReportChoiceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The storefronts eCommerce's reports can be narrowed to (Doc 19 Phase J3). */
class EcommerceReportChoiceController extends Controller
{
    public function __construct(
        protected EcommerceReportChoiceService $choices,
    ) {}

    public function index(Request $request): JsonResponse
    {
        try {
            return response()->json(['data' => new EcommerceReportChoicesResource($this->choices->choices($this->currentWorkspace($request)))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
