<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Subscriptions\ChangeCustomerSubscriptionRenewalRequest;
use App\Http\Requests\Api\Subscriptions\RenewCustomerSubscriptionRequest;
use App\Http\Resources\Subscriptions\CustomerSubscriptionResource;
use App\Models\User\CustomerPlan;
use App\Models\User\CustomerSubscription;
use App\Models\User\Workspace;
use App\Services\Api\Subscriptions\CustomerSubscriptionRenewals;
use App\Services\Api\Subscriptions\CustomerSubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A subscription's renewal (Doc 20 Phase E4b), under Renew Subscriptions:
 * its next term confirmed by hand, that confirmation withdrawn, and how it
 * is renewed changed.
 */
class CustomerSubscriptionRenewalController extends Controller
{
    public function __construct(
        protected CustomerSubscriptionRenewals $renewals,
        protected CustomerSubscriptionService $subscriptionService,
    ) {}

    public function store(RenewCustomerSubscriptionRequest $request, int $id): JsonResponse
    {
        try {
            $workspace    = $this->currentWorkspace($request);
            $subscription = $this->renewals->renew($workspace, $id, $request->user(), $request->validated());

            return response()->json(['message' => "Subscription {$subscription->number}'s next term is confirmed.", 'data' => $this->shown($workspace, $subscription)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        try {
            $workspace    = $this->currentWorkspace($request);
            $subscription = $this->renewals->withdraw($workspace, $id, $request->user());

            return response()->json(['message' => "Subscription {$subscription->number}'s renewal is withdrawn.", 'data' => $this->shown($workspace, $subscription)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function method(ChangeCustomerSubscriptionRenewalRequest $request, int $id): JsonResponse
    {
        try {
            $workspace    = $this->currentWorkspace($request);
            [$subscription, $changed] = $this->renewals->change($workspace, $id, $request->user(), $request->validated());

            $renewal = 'has '.CustomerPlan::RENEWAL_LABELS[$subscription->renewal];
            $price   = ($subscription->renewal_price === CustomerPlan::RENEWAL_PRICE_CURRENT ? "takes its plan's current prices" : 'keeps its price').' at renewal';
            $now     = match ($changed) {
                ['renewal']       => $renewal,
                ['renewal_price'] => $price,
                default           => "{$renewal}, and {$price}",
            };

            return response()->json(['message' => "Subscription {$subscription->number} now {$now}.", 'data' => $this->shown($workspace, $subscription)]);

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
