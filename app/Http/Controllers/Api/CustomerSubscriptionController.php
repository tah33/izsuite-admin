<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Subscriptions\ActivateCustomerSubscriptionRequest;
use App\Http\Requests\Api\Subscriptions\CancelCustomerSubscriptionTrialRequest;
use App\Http\Requests\Api\Subscriptions\ConvertCustomerSubscriptionTrialRequest;
use App\Http\Requests\Api\Subscriptions\CustomerSubscriptionOptionsRequest;
use App\Http\Requests\Api\Subscriptions\ListCustomerSubscriptionsRequest;
use App\Http\Requests\Api\Subscriptions\SaveCustomerSubscriptionRequest;
use App\Http\Requests\Api\Subscriptions\UpdateCustomerSubscriptionDetailsRequest;
use App\Http\Resources\Subscriptions\CustomerSubscriptionListResource;
use App\Http\Resources\Subscriptions\CustomerSubscriptionOptionsResource;
use App\Http\Resources\Subscriptions\CustomerSubscriptionResource;
use App\Models\User\CustomerSubscription;
use App\Models\User\Workspace;
use App\Services\Api\Subscriptions\CustomerSubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Customer subscriptions (Doc 20 Phases B1 and B2): the Subscriptions page,
 * what a subscription's form starts from, one subscription, and one made - as
 * a draft or activated at once - a draft changed, activated or deleted, and
 * an active one's details changed.
 */
class CustomerSubscriptionController extends Controller
{
    public function __construct(
        protected CustomerSubscriptionService $subscriptionService,
    ) {}

    public function index(ListCustomerSubscriptionsRequest $request): JsonResponse
    {
        try {
            $subscriptions = $this->subscriptionService->list($this->currentWorkspace($request), $request->validated(), requested_per_page());

            return response()->json([
                'data'       => CustomerSubscriptionListResource::collection($subscriptions->items()),
                'pagination' => slim_pagination($subscriptions),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function options(CustomerSubscriptionOptionsRequest $request): JsonResponse
    {
        try {
            $keep = $request->integer('plan_id') ?: null;

            return response()->json(['data' => new CustomerSubscriptionOptionsResource($this->subscriptionService->options($this->currentWorkspace($request), $keep, $request->integer('contact_id') ?: null, $request->integer('document_id') ?: null, $request->user(), $request->integer('opportunity_id') ?: null))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function show(Request $request, int $id): JsonResponse
    {
        try {
            $workspace = $this->currentWorkspace($request);

            return response()->json(['data' => $this->shown($workspace, $this->subscriptionService->find($workspace, $id))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(SaveCustomerSubscriptionRequest $request): JsonResponse
    {
        try {
            $workspace    = $this->currentWorkspace($request);
            $subscription = $this->subscriptionService->create($workspace, $request->user(), $request->validated());

            return response()->json([
                'message' => match ($subscription->status) {
                    CustomerSubscription::ACTIVE   => "Subscription {$subscription->number} added and activated.",
                    CustomerSubscription::TRIALING => "Subscription {$subscription->number} added, and its trial started.",
                    default                        => "Subscription {$subscription->number} added as a draft.",
                },
                'data'    => $this->shown($workspace, $subscription),
            ], 201);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function update(SaveCustomerSubscriptionRequest $request, int $id): JsonResponse
    {
        try {
            $workspace    = $this->currentWorkspace($request);
            $subscription = $this->subscriptionService->update($workspace, $id, $request->user(), $request->validated());

            return response()->json(['message' => "Subscription {$subscription->number} saved.", 'data' => $this->shown($workspace, $subscription)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function details(UpdateCustomerSubscriptionDetailsRequest $request, int $id): JsonResponse
    {
        try {
            $workspace    = $this->currentWorkspace($request);
            $subscription = $this->subscriptionService->updateDetails($workspace, $id, $request->user(), $request->validated());

            return response()->json(['message' => "Subscription {$subscription->number}'s details saved.", 'data' => $this->shown($workspace, $subscription)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function activate(ActivateCustomerSubscriptionRequest $request, int $id): JsonResponse
    {
        try {
            $workspace    = $this->currentWorkspace($request);
            $subscription = $this->subscriptionService->activate($workspace, $id, $request->user(), (bool) $request->validated('agreed', false), $request->validated('agreement'));

            return response()->json([
                'message' => $subscription->isTrialing() ? "The trial of subscription {$subscription->number} started." : "Subscription {$subscription->number} activated.",
                'data'    => $this->shown($workspace, $subscription),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** Phase D1: a subscription in its trial made active now, the customer's agreement confirmed. */
    public function convert(ConvertCustomerSubscriptionTrialRequest $request, int $id): JsonResponse
    {
        try {
            $workspace    = $this->currentWorkspace($request);
            $subscription = $this->subscriptionService->convert($workspace, $id, $request->user(), $request->validated('agreement'));

            return response()->json(['message' => "Subscription {$subscription->number} is active.", 'data' => $this->shown($workspace, $subscription)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** Phase D1: a trial cancelled, with why. */
    public function cancel(CancelCustomerSubscriptionTrialRequest $request, int $id): JsonResponse
    {
        try {
            $workspace    = $this->currentWorkspace($request);
            $subscription = $this->subscriptionService->cancelTrial($workspace, $id, $request->user(), $request->validated('reason'));

            return response()->json(['message' => "Subscription {$subscription->number} cancelled.", 'data' => $this->shown($workspace, $subscription)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        try {
            $this->subscriptionService->delete($this->currentWorkspace($request), $id);

            return response()->json(['message' => 'Subscription deleted.']);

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
