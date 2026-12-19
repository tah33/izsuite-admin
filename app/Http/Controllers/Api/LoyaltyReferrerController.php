<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Loyalty\AddLoyaltyReferrerRequest;
use App\Http\Requests\Api\Loyalty\BlockLoyaltyReferrerRequest;
use App\Http\Requests\Api\Loyalty\ListLoyaltyReferrersRequest;
use App\Http\Resources\Loyalty\LoyaltyReferrerResource;
use App\Services\Api\Loyalty\LoyaltyReferrerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Doc 21 Phase H3a: referrers - each customer's own referral code (21.28). */
class LoyaltyReferrerController extends Controller
{
    public function __construct(
        protected LoyaltyReferrerService $referrerService,
    ) {}

    public function index(ListLoyaltyReferrersRequest $request): JsonResponse
    {
        try {
            $page = $this->referrerService->list($this->currentWorkspace($request), $request->validated());

            return response()->json([
                'data'       => LoyaltyReferrerResource::collection($page->items()),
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
            $code = $this->referrerService->find($this->currentWorkspace($request), $id);

            return response()->json(['data' => LoyaltyReferrerResource::detailed($code)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(AddLoyaltyReferrerRequest $request): JsonResponse
    {
        try {
            $code = $this->referrerService->create($this->currentWorkspace($request), $request->user(), (int) $request->validated()['contact_id']);

            return response()->json(['message' => 'Referral code made.', 'data' => LoyaltyReferrerResource::detailed($code)], 201);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function block(BlockLoyaltyReferrerRequest $request, int $id): JsonResponse
    {
        try {
            $code = $this->referrerService->block($this->currentWorkspace($request), $request->user(), $id, $request->validated()['reason']);

            return response()->json(['message' => 'Referrer blocked.', 'data' => LoyaltyReferrerResource::detailed($code)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function unblock(Request $request, int $id): JsonResponse
    {
        try {
            $code = $this->referrerService->unblock($this->currentWorkspace($request), $request->user(), $id);

            return response()->json(['message' => 'Referrer unblocked.', 'data' => LoyaltyReferrerResource::detailed($code)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
