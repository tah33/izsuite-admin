<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Marketing\AddCustomerGroupMemberRequest;
use App\Http\Requests\Api\Marketing\ListCustomerGroupMembersRequest;
use App\Http\Resources\Marketing\CustomerGroupMemberResource;
use App\Http\Resources\Marketing\CustomerGroupResource;
use App\Services\Api\Marketing\CustomerGroupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The contacts in a customer group (Doc 21 Phase B1): paged with View Marketing, put in and taken out under Manage Audiences. */
class MarketingCustomerGroupMemberController extends Controller
{
    public function __construct(
        protected CustomerGroupService $groupService,
    ) {}

    public function index(ListCustomerGroupMembersRequest $request, int $id): JsonResponse
    {
        try {
            $page = $this->groupService->members($this->currentWorkspace($request), $id, $request->validated());

            return response()->json([
                'data'       => CustomerGroupMemberResource::collection($page->items()),
                'pagination' => slim_pagination($page),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(AddCustomerGroupMemberRequest $request, int $id): JsonResponse
    {
        try {
            $group = $this->groupService->addMember($this->currentWorkspace($request), $request->user(), $id, (int) $request->validated('contact_id'));

            return response()->json(['message' => 'Added to the group.', 'data' => new CustomerGroupResource($group)], 201);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function destroy(Request $request, int $id, int $contactId): JsonResponse
    {
        try {
            $group = $this->groupService->removeMember($this->currentWorkspace($request), $id, $contactId);

            return response()->json(['message' => 'Taken out of the group.', 'data' => new CustomerGroupResource($group)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
