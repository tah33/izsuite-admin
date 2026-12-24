<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Sales\StartWarrantyRequest;
use App\Http\Resources\Sales\SalesDocumentResource;
use App\Services\Api\Sales\SalesDocumentService;
use App\Services\Api\Sales\SalesWarrantyService;
use Illuminate\Http\JsonResponse;

/** The activation date of a warranty on an issued invoice (Doc 04 section 15). */
class SalesWarrantyController extends Controller
{
    public function __construct(
        protected SalesWarrantyService $salesWarrantyService,
        protected SalesDocumentService $salesDocumentService,
    ) {}

    public function update(StartWarrantyRequest $request, int $id, int $lineId): JsonResponse
    {
        try {
            $workspace = $this->currentWorkspace($request);
            $date      = $request->validated('activated_on');
            $invoice   = $this->salesWarrantyService->start($workspace, $id, $lineId, $date, $request->validated('part'));

            return response()->json([
                'message' => $date ? 'Activation date saved.' : 'Activation date removed.',
                'data'    => new SalesDocumentResource($invoice, $this->salesDocumentService->today($workspace)),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
