<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Ecommerce\StoreNotificationResource;
use App\Services\Api\Ecommerce\StorefrontCustomerOrders;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** A signed-in storefront customer's notifications (Doc 19 Phase I5): the e-mails sent about their orders, a page at a time, the newest first. */
class StoreAccountNotificationController extends Controller
{
    public function __construct(
        protected StorefrontCustomerOrders $orders,
    ) {}

    public function index(Request $request): JsonResponse
    {
        try {
            $page = $this->orders->notifications($request->attributes->get('storeCustomer'));

            return response()->json(['data' => StoreNotificationResource::collection($page->items()), 'pagination' => slim_pagination($page)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
