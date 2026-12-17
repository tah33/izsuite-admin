<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Marketing\ReorderAudienceFieldsRequest;
use App\Http\Requests\Api\Marketing\SaveAudienceFieldRequest;
use App\Http\Resources\Marketing\AudienceFieldResource;
use App\Services\Api\Marketing\AudienceFieldService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Settings' Audience fields (Doc 21 Phase B3b): listed, added, changed, deleted and put in order. */
class MarketingAudienceFieldController extends Controller
{
    public function __construct(
        protected AudienceFieldService $fieldService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        try {
            return response()->json(['data' => AudienceFieldResource::collection($this->fieldService->index($this->currentWorkspace($request)))]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(SaveAudienceFieldRequest $request): JsonResponse
    {
        try {
            $field = $this->fieldService->create($this->currentWorkspace($request), $request->user(), $request->validated());

            return response()->json(['message' => 'Field added.', 'data' => new AudienceFieldResource($field)], 201);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function update(SaveAudienceFieldRequest $request, int $id): JsonResponse
    {
        try {
            $field = $this->fieldService->update($this->currentWorkspace($request), $id, $request->validated());

            return response()->json(['message' => 'Field saved.', 'data' => new AudienceFieldResource($field)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        try {
            $this->fieldService->delete($this->currentWorkspace($request), $id);

            return response()->json(['message' => 'Field deleted.']);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function reorder(ReorderAudienceFieldsRequest $request): JsonResponse
    {
        try {
            $fields = $this->fieldService->reorder($this->currentWorkspace($request), $request->validated('ids'));

            return response()->json(['message' => 'Order saved.', 'data' => AudienceFieldResource::collection($fields)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
