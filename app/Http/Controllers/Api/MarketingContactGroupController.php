<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Marketing\SaveContactGroupsRequest;
use App\Http\Resources\Marketing\ContactCustomerGroupResource;
use App\Services\Api\Marketing\CustomerGroupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The customer groups a contact is in, on their page (Doc 21 Phase B1): seen with View Marketing, changed under Manage Audiences. */
class MarketingContactGroupController extends Controller
{
    public function __construct(
        protected CustomerGroupService $groupService,
    ) {}

    public function show(Request $request, int $id): JsonResponse
    {
        try {
            $groups = $this->groupService->ofContact($this->currentWorkspace($request), $id);

            return response()->json(['data' => ContactCustomerGroupResource::collection($groups)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function update(SaveContactGroupsRequest $request, int $id): JsonResponse
    {
        try {
            $groups = $this->groupService->setForContact($this->currentWorkspace($request), $request->user(), $id, $request->validated('group_ids'));

            return response()->json(['message' => 'Customer groups saved.', 'data' => ContactCustomerGroupResource::collection($groups)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
