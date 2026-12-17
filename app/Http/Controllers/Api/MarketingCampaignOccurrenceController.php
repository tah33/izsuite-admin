<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Marketing\ListMarketingCampaignOccurrencesRequest;
use App\Http\Resources\Marketing\MarketingCampaignOccurrenceResource;
use App\Services\Api\Marketing\MarketingRecurringCampaigns;
use Illuminate\Http\JsonResponse;

/**
 * The campaigns a recurring one made (Doc 21 Phase E3c, 21.10) - one at each
 * of its times - for anyone who may view Marketing.
 */
class MarketingCampaignOccurrenceController extends Controller
{
    public function __construct(protected MarketingRecurringCampaigns $recurring) {}

    public function index(ListMarketingCampaignOccurrencesRequest $request, int $id): JsonResponse
    {
        try {
            $page = $this->recurring->occurrences($this->currentWorkspace($request), $id, (int) ($request->validated('page') ?? 1));

            return response()->json([
                'data'       => MarketingCampaignOccurrenceResource::collection($page->items()),
                'pagination' => slim_pagination($page),
            ]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
