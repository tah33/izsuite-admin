<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Loyalty\AddLoyaltyMemberRequest;
use App\Http\Requests\Api\Loyalty\AdjustLoyaltyPointsRequest;
use App\Http\Requests\Api\Loyalty\ChangeLoyaltyMemberRequest;
use App\Http\Requests\Api\Loyalty\ListLoyaltyMembersRequest;
use App\Http\Requests\Api\Loyalty\ListLoyaltyPointEntriesRequest;
use App\Http\Resources\Loyalty\LoyaltyMemberOptionsResource;
use App\Http\Resources\Loyalty\LoyaltyMemberResource;
use App\Http\Resources\Loyalty\LoyaltyPointEntryResource;
use App\Services\Api\Loyalty\LoyaltyMemberService;
use App\Services\Api\Loyalty\LoyaltyPointService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Loyalty's members (Doc 21 Phase F2a, 21.21 to 21.23): listed and seen,
 * with their point ledgers, under View Loyalty; added, suspended,
 * reactivated and closed under Manage Loyalty Members; their points
 * adjusted under Adjust Loyalty Points. Those of the programmes the user
 * sees.
 */
class LoyaltyMemberController extends Controller
{
    public function __construct(
        protected LoyaltyMemberService $memberService,
        protected LoyaltyPointService $pointService,
    ) {}

    public function index(ListLoyaltyMembersRequest $request): JsonResponse
    {
        try {
            $page = $this->memberService->list($this->currentWorkspace($request), $request->validated());

            return response()->json([
                'data'       => LoyaltyMemberResource::collection($page->items()),
                'pagination' => slim_pagination($page),
            ]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** The programmes that are or were active: the list's filter, and those a member joins. */
    public function options(Request $request): JsonResponse
    {
        try {
            $programmes = $this->memberService->options($this->currentWorkspace($request));

            return response()->json(['data' => new LoyaltyMemberOptionsResource($programmes)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(AddLoyaltyMemberRequest $request): JsonResponse
    {
        try {
            $details = $this->memberService->add($this->currentWorkspace($request), $request->user(), $request->validated());

            return response()->json(['message' => 'Member added.', 'data' => LoyaltyMemberResource::detailed($details)], 201);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function show(Request $request, int $id): JsonResponse
    {
        try {
            $details = $this->memberService->details($this->currentWorkspace($request), $id);

            return response()->json(['data' => LoyaltyMemberResource::detailed($details)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** A page of the member's point ledger, the latest first. */
    public function entries(ListLoyaltyPointEntriesRequest $request, int $id): JsonResponse
    {
        try {
            $page = $this->memberService->entries($this->currentWorkspace($request), $id, (int) ($request->validated('page') ?? 1));

            return response()->json([
                'data'       => LoyaltyPointEntryResource::collection($page->items()),
                'pagination' => slim_pagination($page),
            ]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function suspend(ChangeLoyaltyMemberRequest $request, int $id): JsonResponse
    {
        try {
            $details = $this->memberService->suspend($this->currentWorkspace($request), $request->user(), $id, $request->validated('reason'));

            return response()->json(['message' => 'Membership suspended: it earns no points until it is reactivated.', 'data' => LoyaltyMemberResource::detailed($details)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function reactivate(Request $request, int $id): JsonResponse
    {
        try {
            $details = $this->memberService->reactivate($this->currentWorkspace($request), $request->user(), $id);

            return response()->json(['message' => 'Membership reactivated: it earns points again.', 'data' => LoyaltyMemberResource::detailed($details)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function close(ChangeLoyaltyMemberRequest $request, int $id): JsonResponse
    {
        try {
            $details = $this->memberService->close($this->currentWorkspace($request), $request->user(), $id, $request->validated('reason'));

            return response()->json(['message' => 'Membership closed: its points have lapsed.', 'data' => LoyaltyMemberResource::detailed($details)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function adjust(AdjustLoyaltyPointsRequest $request, int $id): JsonResponse
    {
        try {
            $details = $this->pointService->adjust($this->currentWorkspace($request), $request->user(), $id, (int) $request->validated('points'), $request->validated('reason'));

            return response()->json(['message' => 'Points adjusted.', 'data' => LoyaltyMemberResource::detailed($details)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
