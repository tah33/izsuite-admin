<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Marketing\AddAudienceMemberRequest;
use App\Http\Requests\Api\Marketing\ListAudienceMembersRequest;
use App\Http\Resources\Marketing\AudienceMemberResource;
use App\Http\Resources\Marketing\AudienceResource;
use App\Services\Api\Marketing\AudienceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The contacts in a static audience (Doc 21 Phase B2a): paged with View Marketing, put in and taken out under Manage Audiences. */
class MarketingAudienceMemberController extends Controller
{
    public function __construct(
        protected AudienceService $audienceService,
    ) {}

    public function index(ListAudienceMembersRequest $request, int $id): JsonResponse
    {
        try {
            $page = $this->audienceService->members($this->currentWorkspace($request), $id, $request->validated());

            return response()->json([
                'data'       => AudienceMemberResource::collection($page->items()),
                'pagination' => slim_pagination($page),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(AddAudienceMemberRequest $request, int $id): JsonResponse
    {
        try {
            $audience = $this->audienceService->addMember($this->currentWorkspace($request), $request->user(), $id, (int) $request->validated('contact_id'));

            return response()->json(['message' => 'Added to the audience.', 'data' => new AudienceResource($audience)], 201);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function destroy(Request $request, int $id, int $contactId): JsonResponse
    {
        try {
            $audience = $this->audienceService->removeMember($this->currentWorkspace($request), $id, $contactId);

            return response()->json(['message' => 'Taken out of the audience.', 'data' => new AudienceResource($audience)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
