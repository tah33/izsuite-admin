<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Marketing\SaveConsentPurposeRequest;
use App\Http\Resources\Crm\CrmOptionResource;
use App\Services\Api\Marketing\MarketingConsentPurposeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The consent purposes in Settings → Marketing, Loyalty and Engagement (Doc 21 Phase A1): one list with CRM's. */
class MarketingConsentPurposeController extends Controller
{
    public function __construct(
        protected MarketingConsentPurposeService $purposeService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        try {
            return response()->json(['data' => CrmOptionResource::collection($this->purposeService->list($this->currentWorkspace($request)))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(SaveConsentPurposeRequest $request): JsonResponse
    {
        try {
            $purpose = $this->purposeService->add($this->currentWorkspace($request), $request->validated());

            return response()->json(['message' => 'Consent purpose added.', 'data' => new CrmOptionResource($purpose)], 201);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function update(SaveConsentPurposeRequest $request, int $id): JsonResponse
    {
        try {
            $purpose = $this->purposeService->update($this->currentWorkspace($request), $id, $request->validated());

            return response()->json(['message' => 'Consent purpose saved.', 'data' => new CrmOptionResource($purpose)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        try {
            $this->purposeService->delete($this->currentWorkspace($request), $id);

            return response()->json(['message' => 'Consent purpose deleted.']);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
