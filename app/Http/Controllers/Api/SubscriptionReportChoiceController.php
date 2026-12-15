<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Reports\SubscriptionReportChoicesResource;
use App\Services\Api\Reports\SubscriptionReportChoiceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The plans Subscriptions' reports can be narrowed to (Doc 20 Phase J1). */
class SubscriptionReportChoiceController extends Controller
{
    public function __construct(
        protected SubscriptionReportChoiceService $choices,
    ) {}

    public function index(Request $request): JsonResponse
    {
        try {
            return response()->json(['data' => new SubscriptionReportChoicesResource($this->choices->choices($this->currentWorkspace($request)))]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
