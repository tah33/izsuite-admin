<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Ecommerce\ApproveEcommerceReturnRequest;
use App\Http\Requests\Api\Ecommerce\ListEcommerceReturnsRequest;
use App\Http\Requests\Api\Ecommerce\RejectEcommerceReturnRequest;
use App\Http\Resources\Ecommerce\EcommerceReturnListResource;
use App\Http\Resources\Ecommerce\EcommerceReturnResource;
use App\Services\Api\Ecommerce\EcommerceReturnService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The business's return requests (Doc 19 Phase I1a): the Returns page and one return whole, under View Orders; approving or rejecting one, under Process Returns. */
class EcommerceReturnController extends Controller
{
    public function __construct(
        protected EcommerceReturnService $returns,
    ) {}

    public function index(ListEcommerceReturnsRequest $request): JsonResponse
    {
        try {
            $page = $this->returns->list($this->currentWorkspace($request), $request->validated(), requested_per_page());

            return response()->json(['data' => EcommerceReturnListResource::collection($page->items()), 'pagination' => slim_pagination($page)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function show(Request $request, int $id): JsonResponse
    {
        try {
            return response()->json(['data' => new EcommerceReturnResource($this->returns->find($this->currentWorkspace($request), $id))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function approve(ApproveEcommerceReturnRequest $request, int $id): JsonResponse
    {
        try {
            $return = $this->returns->approve($this->currentWorkspace($request), $request->user(), $id, $request->validated('instructions'));

            return response()->json(['message' => "Return {$return->number} is approved: the customer is e-mailed.", 'data' => new EcommerceReturnResource($return)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function reject(RejectEcommerceReturnRequest $request, int $id): JsonResponse
    {
        try {
            $return = $this->returns->reject($this->currentWorkspace($request), $request->user(), $id, $request->validated('reason'));

            return response()->json(['message' => "Return {$return->number} is rejected: the customer is e-mailed why.", 'data' => new EcommerceReturnResource($return)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
