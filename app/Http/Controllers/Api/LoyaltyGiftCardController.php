<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Loyalty\AdjustLoyaltyGiftCardRequest;
use App\Http\Requests\Api\Loyalty\CheckLoyaltyGiftCardRequest;
use App\Http\Requests\Api\Loyalty\IssueLoyaltyGiftCardRequest;
use App\Http\Requests\Api\Loyalty\ListLoyaltyGiftCardEntriesRequest;
use App\Http\Requests\Api\Loyalty\ListLoyaltyGiftCardsRequest;
use App\Http\Requests\Api\Loyalty\UpdateLoyaltyGiftCardRequest;
use App\Http\Resources\Loyalty\LoyaltyGiftCardCodeResource;
use App\Http\Resources\Loyalty\LoyaltyGiftCardEntryResource;
use App\Http\Resources\Loyalty\LoyaltyGiftCardResource;
use App\Services\Api\Loyalty\LoyaltyGiftCardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Doc 21 Phase H1a: Loyalty's gift cards (21.27). */
class LoyaltyGiftCardController extends Controller
{
    public function __construct(
        protected LoyaltyGiftCardService $giftCardService,
    ) {}

    public function index(ListLoyaltyGiftCardsRequest $request): JsonResponse
    {
        try {
            $page = $this->giftCardService->list($this->currentWorkspace($request), $request->validated());

            return response()->json([
                'data'       => LoyaltyGiftCardResource::collection($page->items()),
                'pagination' => slim_pagination($page),
            ]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function show(Request $request, int $id): JsonResponse
    {
        try {
            $card = $this->giftCardService->find($this->currentWorkspace($request), $id);

            return response()->json(['data' => LoyaltyGiftCardResource::detailed($card)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** A page of the card's history, the latest first. */
    public function entries(ListLoyaltyGiftCardEntriesRequest $request, int $id): JsonResponse
    {
        try {
            $page = $this->giftCardService->entries($this->currentWorkspace($request), $id, (int) ($request->validated()['page'] ?? 1));

            return response()->json([
                'data'       => LoyaltyGiftCardEntryResource::collection($page->items()),
                'pagination' => slim_pagination($page),
            ]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** A card issued: its whole code given with it, this once. */
    public function store(IssueLoyaltyGiftCardRequest $request): JsonResponse
    {
        try {
            [$card, $code] = $this->giftCardService->issue($this->currentWorkspace($request), $request->user(), $request->validated());

            return response()->json(['message' => 'Gift card issued.', 'data' => LoyaltyGiftCardResource::detailed($card, $code)], 201);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function update(UpdateLoyaltyGiftCardRequest $request, int $id): JsonResponse
    {
        try {
            $card = $this->giftCardService->update($this->currentWorkspace($request), $request->user(), $id, $request->validated());

            return response()->json(['message' => 'Gift card saved.', 'data' => LoyaltyGiftCardResource::detailed($card)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function activate(Request $request, int $id): JsonResponse
    {
        try {
            $card = $this->giftCardService->activate($this->currentWorkspace($request), $request->user(), $id);

            return response()->json(['message' => 'Gift card made active.', 'data' => LoyaltyGiftCardResource::detailed($card)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function disable(Request $request, int $id): JsonResponse
    {
        try {
            $card = $this->giftCardService->disable($this->currentWorkspace($request), $request->user(), $id);

            return response()->json(['message' => 'Gift card disabled.', 'data' => LoyaltyGiftCardResource::detailed($card)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function adjust(AdjustLoyaltyGiftCardRequest $request, int $id): JsonResponse
    {
        try {
            $card = $this->giftCardService->adjust($this->currentWorkspace($request), $request->user(), $id, $request->validated());

            return response()->json(['message' => 'Gift card balance adjusted.', 'data' => LoyaltyGiftCardResource::detailed($card)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** The card's whole code, for whoever manages gift cards. */
    public function code(Request $request, int $id): JsonResponse
    {
        try {
            $code = $this->giftCardService->code($this->currentWorkspace($request), $id);

            return response()->json(['data' => new LoyaltyGiftCardCodeResource($code)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** The card with a code: what is left on it and where it stands. */
    public function check(CheckLoyaltyGiftCardRequest $request): JsonResponse
    {
        try {
            $card = $this->giftCardService->check($this->currentWorkspace($request), $request->validated()['code']);

            return response()->json(['data' => new LoyaltyGiftCardResource($card)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        try {
            $this->giftCardService->delete($this->currentWorkspace($request), $id);

            return response()->json(['message' => 'Gift card deleted.']);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
