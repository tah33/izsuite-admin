<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Subscriptions\ChangeCustomerSubscriptionPlanRequest;
use App\Http\Resources\Subscriptions\CustomerSubscriptionPlanChangeOptionsResource;
use App\Http\Resources\Subscriptions\CustomerSubscriptionPlanChangePreviewResource;
use App\Http\Resources\Subscriptions\CustomerSubscriptionResource;
use App\Services\Api\Subscriptions\CustomerSubscriptionPlanChanges;
use App\Services\Api\Subscriptions\CustomerSubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * An active subscription moved to another plan (Doc 20 Phase E3a - 20.18),
 * under Change Plans: the plans it may move to, what a plan change comes to,
 * shown first, and the change made - today, or scheduled for a day chosen or
 * its next renewal. A scheduled one is cancelled as any change is
 * (CustomerSubscriptionChangeController::cancel).
 */
class CustomerSubscriptionPlanChangeController extends Controller
{
    public function __construct(
        protected CustomerSubscriptionPlanChanges $planChanges,
        protected CustomerSubscriptionService $subscriptionService,
    ) {}

    public function plans(Request $request, int $id): JsonResponse
    {
        try {
            return response()->json(['data' => new CustomerSubscriptionPlanChangeOptionsResource($this->planChanges->options($this->currentWorkspace($request), $id))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function preview(ChangeCustomerSubscriptionPlanRequest $request, int $id): JsonResponse
    {
        try {
            $workspace = $this->currentWorkspace($request);

            return response()->json(['data' => new CustomerSubscriptionPlanChangePreviewResource($this->planChanges->preview($workspace, $id, $request->user(), $request->validated()))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(ChangeCustomerSubscriptionPlanRequest $request, int $id): JsonResponse
    {
        try {
            $workspace               = $this->currentWorkspace($request);
            [$subscription, $change] = $this->planChanges->make($workspace, $id, $request->user(), $request->validated());

            return response()->json([
                'message' => $change->isScheduled()
                    ? "Plan change {$change->number} of {$subscription->number} scheduled."
                    : "Subscription {$subscription->number} moved to {$subscription->plan?->name}.",
                'data'    => new CustomerSubscriptionResource($subscription, $this->subscriptionService->schedule($workspace, $subscription)),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
