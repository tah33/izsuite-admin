<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Marketing\SaveMarketingFollowUpRequest;
use App\Http\Resources\Marketing\MarketingCampaignFollowUpResource;
use App\Services\Api\Marketing\MarketingCampaignFollowUps;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What a campaign's responses make in CRM (Doc 21 Phase D3a, 21.32): seen by
 * anyone who may view Marketing, changed by whoever may create campaigns.
 */
class MarketingCampaignFollowUpController extends Controller
{
    public function __construct(protected MarketingCampaignFollowUps $followUps) {}

    public function show(Request $request, int $id): JsonResponse
    {
        try {
            $followUp = $this->followUps->show($this->currentWorkspace($request), $id);

            return response()->json(['data' => new MarketingCampaignFollowUpResource($followUp)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function update(SaveMarketingFollowUpRequest $request, int $id): JsonResponse
    {
        try {
            $followUp = $this->followUps->save($this->currentWorkspace($request), $request->user(), $id, $request->validated());

            return response()->json(['message' => 'Follow-up saved.', 'data' => new MarketingCampaignFollowUpResource($followUp)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
