<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Marketing\MarketingCampaignResultsResource;
use App\Services\Api\Marketing\MarketingCampaignAttribution;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A campaign's results (Doc 21 Phase D2a, 21.17) - the orders and sales it
 * brought - for anyone who may view Marketing.
 */
class MarketingCampaignResultsController extends Controller
{
    public function __construct(protected MarketingCampaignAttribution $attribution) {}

    public function show(Request $request, int $id): JsonResponse
    {
        try {
            $results = $this->attribution->results($this->currentWorkspace($request), $id);

            return response()->json(['data' => new MarketingCampaignResultsResource($results)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
