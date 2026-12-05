<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Subscriptions\ChangeCustomerSubscriptionRequest;
use App\Http\Resources\Subscriptions\CustomerSubscriptionChangePreviewResource;
use App\Http\Resources\Subscriptions\CustomerSubscriptionResource;
use App\Models\User\CustomerSubscription;
use App\Models\User\Workspace;
use App\Services\Api\Subscriptions\CustomerSubscriptionChanges;
use App\Services\Api\Subscriptions\CustomerSubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * An active subscription's quantities and add-ons changed (Doc 20 Phase
 * D2b), under Edit Active Subscriptions: what a change comes to, shown first;
 * the change made - today, or scheduled for its next renewal; and a
 * scheduled one cancelled.
 */
class CustomerSubscriptionChangeController extends Controller
{
    public function __construct(
        protected CustomerSubscriptionChanges $changes,
        protected CustomerSubscriptionService $subscriptionService,
    ) {}

    public function preview(ChangeCustomerSubscriptionRequest $request, int $id): JsonResponse
    {
        try {
            $workspace = $this->currentWorkspace($request);

            return response()->json(['data' => new CustomerSubscriptionChangePreviewResource($this->changes->preview($workspace, $id, $request->user(), $request->validated()))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(ChangeCustomerSubscriptionRequest $request, int $id): JsonResponse
    {
        try {
            $workspace              = $this->currentWorkspace($request);
            [$subscription, $change] = $this->changes->make($workspace, $id, $request->user(), $request->validated());

            return response()->json([
                'message' => $change->isScheduled()
                    ? "Change {$change->number} of {$subscription->number} scheduled for its next renewal."
                    : "Subscription {$subscription->number} changed.",
                'data'    => $this->shown($workspace, $subscription),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function cancel(Request $request, int $id, int $changeId): JsonResponse
    {
        try {
            $workspace    = $this->currentWorkspace($request);
            $subscription = $this->changes->cancel($workspace, $id, $changeId, $request->user());

            return response()->json(['message' => 'Scheduled change cancelled.', 'data' => $this->shown($workspace, $subscription)]);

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
