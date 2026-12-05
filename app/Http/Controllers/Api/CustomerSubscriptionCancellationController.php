<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Subscriptions\CancelCustomerSubscriptionRequest;
use App\Http\Resources\Subscriptions\CustomerSubscriptionCancellationPreviewResource;
use App\Http\Resources\Subscriptions\CustomerSubscriptionResource;
use App\Models\User\CustomerSubscription;
use App\Models\User\Workspace;
use App\Services\Api\Subscriptions\CustomerSubscriptionCancellation;
use App\Services\Api\Subscriptions\CustomerSubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * An active subscription cancelled (Doc 20 Phase E1): what it would do,
 * shown first; cancelled at once under Cancel Immediately, or its
 * cancellation scheduled under Schedule Cancellation; and a scheduled one
 * withdrawn (Keep Subscription).
 */
class CustomerSubscriptionCancellationController extends Controller
{
    public function __construct(
        protected CustomerSubscriptionCancellation $cancellation,
        protected CustomerSubscriptionService $subscriptionService,
    ) {}

    public function preview(CancelCustomerSubscriptionRequest $request, int $id): JsonResponse
    {
        try {
            $workspace = $this->currentWorkspace($request);

            return response()->json(['data' => new CustomerSubscriptionCancellationPreviewResource($this->cancellation->preview($workspace, $id, $request->user(), $request->validated()))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(CancelCustomerSubscriptionRequest $request, int $id): JsonResponse
    {
        try {
            $workspace    = $this->currentWorkspace($request);
            $subscription = $this->cancellation->cancel($workspace, $id, $request->user(), $request->validated());

            return response()->json([
                'message' => $subscription->isCancelling()
                    ? "Subscription {$subscription->number} is to be cancelled on {$subscription->cancels_on->format('d M Y')}."
                    : "Subscription {$subscription->number} cancelled.",
                'data'    => $this->shown($workspace, $subscription),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function keep(Request $request, int $id): JsonResponse
    {
        try {
            $workspace    = $this->currentWorkspace($request);
            $subscription = $this->cancellation->keep($workspace, $id, $request->user());

            return response()->json(['message' => "Subscription {$subscription->number} kept: its cancellation withdrawn.", 'data' => $this->shown($workspace, $subscription)]);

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
