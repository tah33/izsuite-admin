<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Subscriptions\PauseCustomerSubscriptionRequest;
use App\Http\Requests\Api\Subscriptions\RescheduleCustomerSubscriptionResumeRequest;
use App\Http\Resources\Subscriptions\CustomerSubscriptionPausePreviewResource;
use App\Http\Resources\Subscriptions\CustomerSubscriptionResource;
use App\Models\User\CustomerSubscription;
use App\Models\User\Workspace;
use App\Services\Api\Subscriptions\CustomerSubscriptionPausing;
use App\Services\Api\Subscriptions\CustomerSubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * An active subscription paused and resumed (Doc 20 Phase E2a), under
 * Pause and Resume: what pausing it would do, shown first; paused; its day
 * to resume changed; and resumed by hand.
 */
class CustomerSubscriptionPauseController extends Controller
{
    public function __construct(
        protected CustomerSubscriptionPausing $pausing,
        protected CustomerSubscriptionService $subscriptionService,
    ) {}

    public function preview(PauseCustomerSubscriptionRequest $request, int $id): JsonResponse
    {
        try {
            $workspace = $this->currentWorkspace($request);

            return response()->json(['data' => new CustomerSubscriptionPausePreviewResource($this->pausing->preview($workspace, $id, $request->user(), $request->validated()))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(PauseCustomerSubscriptionRequest $request, int $id): JsonResponse
    {
        try {
            $workspace    = $this->currentWorkspace($request);
            $subscription = $this->pausing->pause($workspace, $id, $request->user(), $request->validated());

            return response()->json(['message' => "Subscription {$subscription->number} paused.", 'data' => $this->shown($workspace, $subscription)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function update(RescheduleCustomerSubscriptionResumeRequest $request, int $id): JsonResponse
    {
        try {
            $workspace    = $this->currentWorkspace($request);
            $subscription = $this->pausing->reschedule($workspace, $id, $request->user(), $request->validated());
            $resumesOn    = $subscription->pause?->resumes_on;

            return response()->json([
                'message' => $resumesOn ? "Subscription {$subscription->number} resumes on {$resumesOn->format('d M Y')}." : "Subscription {$subscription->number} is resumed by hand.",
                'data'    => $this->shown($workspace, $subscription),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function resume(Request $request, int $id): JsonResponse
    {
        try {
            $workspace    = $this->currentWorkspace($request);
            $subscription = $this->pausing->resume($workspace, $id, $request->user());

            return response()->json(['message' => "Subscription {$subscription->number} resumed.", 'data' => $this->shown($workspace, $subscription)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    private function shown(Workspace $workspace, CustomerSubscription $subscription): CustomerSubscriptionResource
    {
        return new CustomerSubscriptionResource($subscription, $this->subscriptionService->schedule($workspace, $subscription));
    }
}
