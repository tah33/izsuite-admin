<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Marketing\SaveContactAudienceValuesRequest;
use App\Http\Resources\Marketing\ContactAudienceFieldResource;
use App\Services\Api\Marketing\ContactAudienceValueService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** A contact's values in the Audience fields, on their page (Doc 21 Phase B3b): seen with View Marketing, changed under Manage Audiences. */
class MarketingContactAudienceFieldController extends Controller
{
    public function __construct(
        protected ContactAudienceValueService $valueService,
    ) {}

    public function show(Request $request, int $id): JsonResponse
    {
        try {
            $fields = $this->valueService->ofContact($this->currentWorkspace($request), $id);

            return response()->json(['data' => ContactAudienceFieldResource::collection($fields)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function update(SaveContactAudienceValuesRequest $request, int $id): JsonResponse
    {
        try {
            $fields = $this->valueService->setForContact($this->currentWorkspace($request), $request->user(), $id, $request->validated('values'));

            return response()->json(['message' => 'Audience fields saved.', 'data' => ContactAudienceFieldResource::collection($fields)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
