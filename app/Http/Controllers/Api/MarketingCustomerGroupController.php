<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Marketing\ListCustomerGroupsRequest;
use App\Http\Requests\Api\Marketing\SaveCustomerGroupRequest;
use App\Http\Resources\Marketing\CustomerGroupResource;
use App\Http\Resources\Marketing\CustomerGroupUsesResource;
use App\Services\Api\Marketing\CustomerGroupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Customer groups (Doc 21 Phase B1): listed with View Marketing, made, changed and deleted under Manage Audiences. */
class MarketingCustomerGroupController extends Controller
{
    public function __construct(
        protected CustomerGroupService $groupService,
    ) {}

    public function index(ListCustomerGroupsRequest $request): JsonResponse
    {
        try {
            $groups = $this->groupService->list($this->currentWorkspace($request), $request->validated('search'));

            return response()->json(['data' => CustomerGroupResource::collection($groups)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function show(Request $request, int $id): JsonResponse
    {
        try {
            $group = $this->groupService->find($this->currentWorkspace($request), $id);

            return response()->json(['data' => new CustomerGroupResource($group)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** Doc 21 Phase K1: what the group's Delete dialog says uses it. */
    public function uses(Request $request, int $id): JsonResponse
    {
        try {
            return response()->json(['data' => new CustomerGroupUsesResource($this->groupService->uses($this->currentWorkspace($request), $id))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(SaveCustomerGroupRequest $request): JsonResponse
    {
        try {
            $group = $this->groupService->create($this->currentWorkspace($request), $request->user(), $request->validated());

            return response()->json(['message' => 'Customer group added.', 'data' => new CustomerGroupResource($group)], 201);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function update(SaveCustomerGroupRequest $request, int $id): JsonResponse
    {
        try {
            $group = $this->groupService->update($this->currentWorkspace($request), $id, $request->validated());

            return response()->json(['message' => 'Customer group saved.', 'data' => new CustomerGroupResource($group)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        try {
            $this->groupService->delete($this->currentWorkspace($request), $id);

            return response()->json(['message' => 'Customer group deleted. Its contacts stay as they were.']);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
