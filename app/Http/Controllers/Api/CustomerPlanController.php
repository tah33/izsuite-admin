<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Subscriptions\ChangeCustomerPlanStatusRequest;
use App\Http\Requests\Api\Subscriptions\ListCustomerPlansRequest;
use App\Http\Requests\Api\Subscriptions\SaveCustomerPlanRequest;
use App\Http\Resources\Subscriptions\CustomerPlanDefaultsResource;
use App\Http\Resources\Subscriptions\CustomerPlanListResource;
use App\Http\Resources\Subscriptions\CustomerPlanResource;
use App\Http\Resources\Subscriptions\CustomerPlanVersionResource;
use App\Models\User\CustomerPlan;
use App\Services\Api\Subscriptions\CustomerPlanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Subscription plans (Doc 20 Phase A1): the Plans page, what a new plan
 * starts with, one plan and one of its versions, a plan made, changed,
 * moved between its statuses or deleted.
 */
class CustomerPlanController extends Controller
{
    public function __construct(
        protected CustomerPlanService $planService,
    ) {}

    public function index(ListCustomerPlansRequest $request): JsonResponse
    {
        try {
            $plans = $this->planService->list($this->currentWorkspace($request), $request->validated(), requested_per_page());

            return response()->json([
                'data'       => CustomerPlanListResource::collection($plans->items()),
                'pagination' => slim_pagination($plans),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function defaults(Request $request): JsonResponse
    {
        try {
            return response()->json(['data' => new CustomerPlanDefaultsResource($this->planService->defaults($this->currentWorkspace($request)))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function show(Request $request, int $id): JsonResponse
    {
        try {
            return response()->json(['data' => new CustomerPlanResource($this->planService->find($this->currentWorkspace($request), $id))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function version(Request $request, int $id, int $version): JsonResponse
    {
        try {
            return response()->json(['data' => new CustomerPlanVersionResource($this->planService->version($this->currentWorkspace($request), $id, $version))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(SaveCustomerPlanRequest $request): JsonResponse
    {
        try {
            $plan = $this->planService->create($this->currentWorkspace($request), $request->user(), $request->validated());

            return response()->json([
                'message' => $plan->status === CustomerPlan::ACTIVE ? "Plan \"{$plan->name}\" added and activated." : "Plan \"{$plan->name}\" added as a draft.",
                'data'    => new CustomerPlanResource($plan),
            ], 201);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function update(SaveCustomerPlanRequest $request, int $id): JsonResponse
    {
        try {
            [$plan, $version] = $this->planService->update($this->currentWorkspace($request), $id, $request->user(), $request->validated());

            return response()->json([
                'message' => $version ? "Plan \"{$plan->name}\" saved as version {$version}." : "Plan \"{$plan->name}\" saved.",
                'data'    => new CustomerPlanResource($plan),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function status(ChangeCustomerPlanStatusRequest $request, int $id): JsonResponse
    {
        try {
            [$plan, $done] = $this->planService->changeStatus($this->currentWorkspace($request), $id, $request->user(), $request->validated('status'));

            return response()->json(['message' => "Plan \"{$plan->name}\" {$done}.", 'data' => new CustomerPlanResource($plan)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        try {
            $this->planService->delete($this->currentWorkspace($request), $id);

            return response()->json(['message' => 'Plan deleted.']);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
