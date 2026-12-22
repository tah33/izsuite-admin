<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Pos\CancelPosSaleRequest;
use App\Http\Requests\Api\Pos\TakePosPaymentRequest;
use App\Http\Resources\Pos\PosOrderResource;
use App\Http\Resources\Pos\PosWaitingSaleResource;
use App\Services\Api\Pos\PosSaleCancellation;
use App\Services\Api\Pos\PosWaitingSales;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** POS sales waiting for their payment (Doc 18 section 18.10): a session's, another payment taken for one, and one cancelled. */
class PosWaitingSaleController extends Controller
{
    public function __construct(
        protected PosWaitingSales $waitingSales,
        protected PosSaleCancellation $cancellation,
    ) {}

    public function index(Request $request, int $id): JsonResponse
    {
        try {
            return response()->json(['data' => PosWaitingSaleResource::collection($this->waitingSales->of($this->currentWorkspace($request), $id))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function pay(TakePosPaymentRequest $request, int $id): JsonResponse
    {
        try {
            $order = $this->waitingSales->take($this->currentWorkspace($request), $id, $request->validated('payments'));

            return response()->json([
                'message' => $order->isWaiting() ? "The payment for {$order->number} waits to be confirmed." : "Sale {$order->number} completed.",
                'data'    => new PosOrderResource($order),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function cancel(CancelPosSaleRequest $request, int $id): JsonResponse
    {
        try {
            $order = $this->cancellation->cancel($this->currentWorkspace($request), $id, trim($request->validated('reason')));

            return response()->json([
                'message' => "Sale {$order->number} is cancelled.".($order->givenBack() === '' ? '' : " Give back {$order->givenBack()}."),
                'data'    => new PosOrderResource($order),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
