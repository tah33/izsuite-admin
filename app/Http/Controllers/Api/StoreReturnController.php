<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Ecommerce\SubmitStoreReturnRequest;
use App\Http\Resources\Ecommerce\StoreReturnResource;
use App\Models\User\EcommerceReturn;
use App\Services\Api\Ecommerce\StorefrontReturns;
use Illuminate\Http\JsonResponse;

/** A customer's request to return some of an order's products (Doc 19 Phase I1a): from the order's own page, by its link's key, or from their account. */
class StoreReturnController extends Controller
{
    public function __construct(
        protected StorefrontReturns $returns,
    ) {}

    public function byKey(SubmitStoreReturnRequest $request, string $code, string $key): JsonResponse
    {
        try {
            return $this->sent($this->returns->byKey($code, $key, $request->validated()));

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function ofAccount(SubmitStoreReturnRequest $request, string $code, string $order): JsonResponse
    {
        try {
            return $this->sent($this->returns->ofAccount($request->attributes->get('storeCustomer'), (int) $order, $request->validated()));

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    private function sent(EcommerceReturn $return): JsonResponse
    {
        return response()->json(['message' => "Your return request {$return->number} is sent: we will let you know by e-mail once we have looked at it.", 'data' => new StoreReturnResource($return)], 201);
    }
}
