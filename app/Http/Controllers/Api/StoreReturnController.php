<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Ecommerce\SubmitStoreReturnRequest;
use App\Http\Resources\Ecommerce\StoreReturnResource;
use App\Http\Resources\Ecommerce\StoreReturnWithdrawalResource;
use App\Models\User\EcommerceReturn;
use App\Services\Api\Ecommerce\StorefrontReturns;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** A customer's request to return some of an order's products (Doc 19 Phase I1a): from the order's own page, by its link's key, or from their account - and (Phase I1b) withdrawn the same two ways. */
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

    /** Phase I1b: a return still Requested withdrawn from the order's own page. */
    public function withdrawByKey(string $code, string $key, string $number): JsonResponse
    {
        try {
            return $this->withdrawn($this->returns->withdrawByKey($code, $key, $number));

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** Phase I1b: likewise, from the account's order page. */
    public function withdrawOfAccount(Request $request, string $code, string $order, string $number): JsonResponse
    {
        try {
            return $this->withdrawn($this->returns->withdrawOfAccount($request->attributes->get('storeCustomer'), (int) $order, $number));

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** $withdrawal: the return withdrawn, and what of its order may be asked to return now. */
    private function withdrawn(array $withdrawal): JsonResponse
    {
        return response()->json(['message' => __('You withdrew your return request :number.', ['number' => $withdrawal['return']->number]), 'data' => new StoreReturnWithdrawalResource($withdrawal)]);
    }

    private function sent(EcommerceReturn $return): JsonResponse
    {
        return response()->json(['message' => __('Your return request :number is sent: we will let you know by e-mail once we have looked at it.', ['number' => $return->number]), 'data' => new StoreReturnResource($return)], 201);
    }
}
