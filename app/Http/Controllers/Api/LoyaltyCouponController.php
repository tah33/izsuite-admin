<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Loyalty\ListLoyaltyCouponRedemptionsRequest;
use App\Http\Requests\Api\Loyalty\ListLoyaltyCouponsRequest;
use App\Http\Requests\Api\Loyalty\SaveLoyaltyCouponRequest;
use App\Http\Resources\Loyalty\LoyaltyCouponOptionsResource;
use App\Http\Resources\Loyalty\LoyaltyCouponRedemptionResource;
use App\Http\Resources\Loyalty\LoyaltyCouponResource;
use App\Services\Api\Loyalty\LoyaltyCouponService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Doc 21 Phase G1a: Loyalty's coupons (21.26). */
class LoyaltyCouponController extends Controller
{
    public function __construct(
        protected LoyaltyCouponService $couponService,
    ) {}

    public function index(ListLoyaltyCouponsRequest $request): JsonResponse
    {
        try {
            $page = $this->couponService->list($this->currentWorkspace($request), $request->validated());

            return response()->json([
                'data'       => LoyaltyCouponResource::collection($page->items()),
                'pagination' => slim_pagination($page),
            ]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function options(Request $request): JsonResponse
    {
        try {
            $options = $this->couponService->options($this->currentWorkspace($request));

            return response()->json(['data' => new LoyaltyCouponOptionsResource($options)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function show(Request $request, int $id): JsonResponse
    {
        try {
            $coupon = $this->couponService->find($this->currentWorkspace($request), $id);

            return response()->json(['data' => LoyaltyCouponResource::detailed($coupon)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** A page of the coupon's uses, the latest first (Doc 21 Phase G2a). */
    public function redemptions(ListLoyaltyCouponRedemptionsRequest $request, int $id): JsonResponse
    {
        try {
            $page = $this->couponService->redemptions($this->currentWorkspace($request), $id, (int) ($request->validated()['page'] ?? 1));

            return response()->json([
                'data'       => LoyaltyCouponRedemptionResource::collection($page->items()),
                'pagination' => slim_pagination($page),
            ]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(SaveLoyaltyCouponRequest $request): JsonResponse
    {
        try {
            $coupon = $this->couponService->create($this->currentWorkspace($request), $request->user(), $request->validated());

            return response()->json(['message' => 'Coupon added.', 'data' => LoyaltyCouponResource::detailed($coupon)], 201);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function update(SaveLoyaltyCouponRequest $request, int $id): JsonResponse
    {
        try {
            $coupon = $this->couponService->update($this->currentWorkspace($request), $request->user(), $id, $request->validated());

            return response()->json(['message' => 'Coupon saved.', 'data' => LoyaltyCouponResource::detailed($coupon)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        try {
            $this->couponService->delete($this->currentWorkspace($request), $id);

            return response()->json(['message' => 'Coupon deleted.']);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
