<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Marketing\MarketingCampaignEngagementResource;
use App\Services\Api\Marketing\MarketingCampaignEngagement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A campaign's engagement (Doc 21 Phase D1, 21.16) - its opens, clicks and
 * unsubscribes - for anyone who may view Marketing.
 */
class MarketingCampaignEngagementController extends Controller
{
    public function __construct(protected MarketingCampaignEngagement $engagement) {}

    public function show(Request $request, int $id): JsonResponse
    {
        try {
            $engagement = $this->engagement->show($this->currentWorkspace($request), $id);

            return response()->json(['data' => new MarketingCampaignEngagementResource($engagement)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
