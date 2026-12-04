<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Subscriptions\SaveCustomerUsageMetricRequest;
use App\Http\Resources\Subscriptions\CustomerUsageMetricResource;
use App\Services\Api\Subscriptions\CustomerUsageMetricService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Usage metrics (Doc 20 Phase A2): listed for Settings → Customer
 * Subscriptions and for a plan's metered lines, and added, changed or
 * deleted in the settings.
 */
class CustomerUsageMetricController extends Controller
{
    public function __construct(
        protected CustomerUsageMetricService $metricService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        try {
            return response()->json(['data' => CustomerUsageMetricResource::collection($this->metricService->list($this->currentWorkspace($request)))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(SaveCustomerUsageMetricRequest $request): JsonResponse
    {
        try {
            $metric = $this->metricService->create($this->currentWorkspace($request), $request->validated());

            return response()->json(['message' => "Usage metric \"{$metric->name}\" added.", 'data' => new CustomerUsageMetricResource($metric)], 201);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function update(SaveCustomerUsageMetricRequest $request, int $id): JsonResponse
    {
        try {
            $metric = $this->metricService->update($this->currentWorkspace($request), $id, $request->validated());

            return response()->json(['message' => "Usage metric \"{$metric->name}\" saved.", 'data' => new CustomerUsageMetricResource($metric)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        try {
            $this->metricService->delete($this->currentWorkspace($request), $id);

            return response()->json(['message' => 'Usage metric deleted.']);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
