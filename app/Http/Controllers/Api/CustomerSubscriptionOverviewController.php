<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Subscriptions\CustomerSubscriptionOverviewRequest;
use App\Http\Resources\Subscriptions\CustomerSubscriptionCustomerResource;
use App\Http\Resources\Subscriptions\CustomerSubscriptionOverviewResource;
use App\Services\Api\Subscriptions\CustomerSubscriptionOverviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The Subscriptions Overview (Doc 20 Phase I1): MRR, ARR and churn - subscriptions now and in a period, at the user's locations - and (Phase I2a) a customer's MRR, for their contact page. */
class CustomerSubscriptionOverviewController extends Controller
{
    public function __construct(
        protected CustomerSubscriptionOverviewService $overview,
    ) {}

    public function show(CustomerSubscriptionOverviewRequest $request): JsonResponse
    {
        try {
            return response()->json(['data' => new CustomerSubscriptionOverviewResource($this->overview->overview($this->currentWorkspace($request), $request->validated()))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function customer(Request $request, int $contactId): JsonResponse
    {
        try {
            return response()->json(['data' => new CustomerSubscriptionCustomerResource($this->overview->customer($this->currentWorkspace($request), $contactId))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
