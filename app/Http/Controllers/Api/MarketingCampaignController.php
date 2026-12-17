<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Marketing\ListMarketingCampaignsRequest;
use App\Http\Requests\Api\Marketing\SaveMarketingCampaignRequest;
use App\Http\Requests\Api\Marketing\ScheduleMarketingCampaignRequest;
use App\Http\Requests\Api\Marketing\SendBackMarketingCampaignRequest;
use App\Http\Resources\Marketing\MarketingCampaignOptionsResource;
use App\Http\Resources\Marketing\MarketingCampaignResource;
use App\Models\User\MarketingCampaign;
use App\Services\Api\Marketing\MarketingCampaignService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Marketing's campaigns (Doc 21 Phase C2a): listed and seen with View
 * Marketing; added, changed and deleted under Create Campaigns; scheduled,
 * taken back to a draft and cancelled under Schedule Campaigns; approved or
 * sent back under Approve Campaigns. Each at the locations the user may use.
 */
class MarketingCampaignController extends Controller
{
    public function __construct(
        protected MarketingCampaignService $campaignService,
    ) {}

    public function index(ListMarketingCampaignsRequest $request): JsonResponse
    {
        try {
            $page = $this->campaignService->list($this->currentWorkspace($request), $request->validated());

            return response()->json([
                'data'       => MarketingCampaignResource::collection($page->items()),
                'pagination' => slim_pagination($page),
            ]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** What a campaign is made from: the audiences, templates, consent purposes and locations to choose from. */
    public function options(Request $request): JsonResponse
    {
        try {
            $options = $this->campaignService->options($this->currentWorkspace($request));

            return response()->json(['data' => new MarketingCampaignOptionsResource($options)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function show(Request $request, int $id): JsonResponse
    {
        try {
            $campaign = $this->campaignService->find($this->currentWorkspace($request), $id);

            return response()->json(['data' => MarketingCampaignResource::detailed($campaign)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(SaveMarketingCampaignRequest $request): JsonResponse
    {
        try {
            $campaign = $this->campaignService->create($this->currentWorkspace($request), $request->user(), $request->validated());

            return response()->json(['message' => 'Campaign added, as a draft.', 'data' => MarketingCampaignResource::detailed($campaign)], 201);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function update(SaveMarketingCampaignRequest $request, int $id): JsonResponse
    {
        try {
            $campaign = $this->campaignService->update($this->currentWorkspace($request), $request->user(), $id, $request->validated());

            return response()->json(['message' => 'Campaign saved.', 'data' => MarketingCampaignResource::detailed($campaign)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function schedule(ScheduleMarketingCampaignRequest $request, int $id): JsonResponse
    {
        try {
            $campaign = $this->campaignService->schedule($this->currentWorkspace($request), $request->user(), $id, $request->validated());
            $message  = $campaign->status === MarketingCampaign::AWAITING_APPROVAL ? 'Sent for approval.' : 'Campaign scheduled.';

            return response()->json(['message' => $message, 'data' => MarketingCampaignResource::detailed($campaign)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        try {
            $campaign = $this->campaignService->approve($this->currentWorkspace($request), $request->user(), $id);

            return response()->json(['message' => 'Approved: the campaign is scheduled.', 'data' => MarketingCampaignResource::detailed($campaign)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function sendBack(SendBackMarketingCampaignRequest $request, int $id): JsonResponse
    {
        try {
            $campaign = $this->campaignService->sendBack($this->currentWorkspace($request), $request->user(), $id, $request->validated('reason'));

            return response()->json(['message' => 'Sent back, as a draft.', 'data' => MarketingCampaignResource::detailed($campaign)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function unschedule(Request $request, int $id): JsonResponse
    {
        try {
            $campaign = $this->campaignService->unschedule($this->currentWorkspace($request), $request->user(), $id);

            return response()->json(['message' => 'Back to a draft.', 'data' => MarketingCampaignResource::detailed($campaign)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        try {
            $campaign = $this->campaignService->cancel($this->currentWorkspace($request), $request->user(), $id);

            return response()->json(['message' => 'Campaign cancelled.', 'data' => MarketingCampaignResource::detailed($campaign)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        try {
            $this->campaignService->delete($this->currentWorkspace($request), $id);

            return response()->json(['message' => 'Campaign deleted.']);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
