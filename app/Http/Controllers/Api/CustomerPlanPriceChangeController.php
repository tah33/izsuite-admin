<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Subscriptions\AnswerCustomerSubscriptionPriceChangeRequest;
use App\Http\Requests\Api\Subscriptions\CustomerPlanPriceChangeRequest;
use App\Http\Resources\Subscriptions\CustomerPlanPriceChangePreviewResource;
use App\Http\Resources\Subscriptions\CustomerPlanPriceChangesResource;
use App\Http\Resources\Subscriptions\CustomerSubscriptionResource;
use App\Services\Api\Subscriptions\CustomerSubscriptionPriceChanges;
use App\Services\Api\Subscriptions\CustomerSubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A plan's new prices applied to its subscriptions on an earlier version
 * (Doc 20 Phase E4a - 20.19), under Manage Pricing: those subscriptions,
 * what applying the new prices would come to, shown first, then each
 * subscription's price change scheduled - at its next renewal or from a day
 * chosen, its customer told - and a customer's answer recorded. A waiting
 * one is cancelled as any change is (CustomerSubscriptionChangeController).
 */
class CustomerPlanPriceChangeController extends Controller
{
    public function __construct(
        protected CustomerSubscriptionPriceChanges $priceChanges,
        protected CustomerSubscriptionService $subscriptionService,
    ) {}

    public function index(Request $request, int $id): JsonResponse
    {
        try {
            return response()->json(['data' => new CustomerPlanPriceChangesResource($this->priceChanges->candidates($this->currentWorkspace($request), $id))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function preview(CustomerPlanPriceChangeRequest $request, int $id): JsonResponse
    {
        try {
            return response()->json(['data' => new CustomerPlanPriceChangePreviewResource($this->priceChanges->preview($this->currentWorkspace($request), $id, $request->validated()))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(CustomerPlanPriceChangeRequest $request, int $id): JsonResponse
    {
        try {
            ['made' => $made, 'candidates' => $candidates] = $this->priceChanges->make($this->currentWorkspace($request), $id, $request->user(), $request->validated());
            $count                                          = count($made);

            return response()->json([
                'message' => $count === 1 ? "New price scheduled for {$made[0][0]->number}." : "New price scheduled for {$count} subscriptions.",
                'data'    => new CustomerPlanPriceChangesResource($candidates),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function answer(AnswerCustomerSubscriptionPriceChangeRequest $request, int $id, int $changeId): JsonResponse
    {
        try {
            $workspace               = $this->currentWorkspace($request);
            [$subscription, $change] = $this->priceChanges->answer($workspace, $id, $changeId, $request->user(), $request->validated());

            return response()->json([
                'message' => $change->isScheduled() ? "Accepted: the new price applies from its day." : 'Declined: it keeps its price.',
                'data'    => new CustomerSubscriptionResource($subscription, $this->subscriptionService->schedule($workspace, $subscription)),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
