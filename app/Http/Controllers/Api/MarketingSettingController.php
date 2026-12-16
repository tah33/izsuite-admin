<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Marketing\SaveMarketingSettingsRequest;
use App\Http\Resources\Marketing\MarketingSettingsResource;
use App\Services\Api\Marketing\MarketingSettingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Settings → Marketing, Loyalty and Engagement (Doc 21 Phase A1): the sender, reply-to and default language. */
class MarketingSettingController extends Controller
{
    public function __construct(
        protected MarketingSettingService $settingService,
    ) {}

    public function show(Request $request): JsonResponse
    {
        try {
            return response()->json(['data' => new MarketingSettingsResource($this->settingService->show($this->currentWorkspace($request)))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function update(SaveMarketingSettingsRequest $request): JsonResponse
    {
        try {
            $settings = $this->settingService->save($this->currentWorkspace($request), $request->validated());

            return response()->json(['message' => 'Marketing settings saved.', 'data' => new MarketingSettingsResource($settings)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
