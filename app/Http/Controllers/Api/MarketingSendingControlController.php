<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Marketing\SaveMarketingSendingRequest;
use App\Http\Resources\Marketing\MarketingSendingControlsResource;
use App\Services\Api\Marketing\MarketingSendingControls;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Settings → Marketing's Sending Controls (Doc 21 section 21.18, Phase
 * C4a): the daily and campaign limits, the frequency cap, the quiet hours,
 * the countries campaigns are not sent to and the retries - under Manage
 * Marketing Settings, while Marketing is on.
 */
class MarketingSendingControlController extends Controller
{
    public function __construct(
        protected MarketingSendingControls $controls,
    ) {}

    public function show(Request $request): JsonResponse
    {
        try {
            return response()->json(['data' => new MarketingSendingControlsResource($this->controls->show($this->currentWorkspace($request)))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function update(SaveMarketingSendingRequest $request): JsonResponse
    {
        try {
            $controls = $this->controls->save($this->currentWorkspace($request), $request->validated());

            return response()->json(['message' => 'Sending controls saved.', 'data' => new MarketingSendingControlsResource($controls)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
