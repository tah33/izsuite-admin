<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Ecommerce\EcommerceOverviewRequest;
use App\Http\Resources\Ecommerce\EcommerceOverviewResource;
use App\Services\Api\Ecommerce\EcommerceOverviewService;
use Illuminate\Http\JsonResponse;

/** The eCommerce Overview (Doc 19 Phase J1): eCommerce in a period, at the user's locations. */
class EcommerceOverviewController extends Controller
{
    public function __construct(
        protected EcommerceOverviewService $overview,
    ) {}

    public function show(EcommerceOverviewRequest $request): JsonResponse
    {
        try {
            return response()->json(['data' => new EcommerceOverviewResource($this->overview->overview($this->currentWorkspace($request), $request->validated()))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
