<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Subscriptions\SaveCustomerSubscriptionSettingsRequest;
use App\Http\Resources\Subscriptions\CustomerSubscriptionSettingsResource;
use App\Services\Api\Subscriptions\CustomerSubscriptionSettingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Settings → Customer Subscriptions (Doc 20 Phase A1): the subscriptions' numbering, and what a new plan starts with. */
class CustomerSubscriptionSettingController extends Controller
{
    public function __construct(
        protected CustomerSubscriptionSettingService $settingService,
    ) {}

    public function show(Request $request): JsonResponse
    {
        try {
            return response()->json(['data' => new CustomerSubscriptionSettingsResource($this->settingService->show($this->currentWorkspace($request)))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function update(SaveCustomerSubscriptionSettingsRequest $request): JsonResponse
    {
        try {
            $settings = $this->settingService->save($this->currentWorkspace($request), $request->validated());

            return response()->json(['message' => 'Customer Subscriptions settings saved.', 'data' => new CustomerSubscriptionSettingsResource($settings)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
