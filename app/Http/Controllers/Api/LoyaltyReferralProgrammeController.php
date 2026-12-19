<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Loyalty\ListLoyaltyReferralProgrammesRequest;
use App\Http\Requests\Api\Loyalty\SaveLoyaltyReferralProgrammeRequest;
use App\Http\Resources\Loyalty\LoyaltyReferralProgrammeOptionsResource;
use App\Http\Resources\Loyalty\LoyaltyReferralProgrammeResource;
use App\Services\Api\Loyalty\LoyaltyReferralProgrammeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Doc 21 Phase H3a: Loyalty's referral programmes (21.28). */
class LoyaltyReferralProgrammeController extends Controller
{
    public function __construct(
        protected LoyaltyReferralProgrammeService $programmeService,
    ) {}

    public function index(ListLoyaltyReferralProgrammesRequest $request): JsonResponse
    {
        try {
            $page = $this->programmeService->list($this->currentWorkspace($request), $request->validated());

            return response()->json([
                'data'       => LoyaltyReferralProgrammeResource::collection($page->items()),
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
            $options = $this->programmeService->options($this->currentWorkspace($request));

            return response()->json(['data' => new LoyaltyReferralProgrammeOptionsResource($options)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function show(Request $request, int $id): JsonResponse
    {
        try {
            $programme = $this->programmeService->find($this->currentWorkspace($request), $id);

            return response()->json(['data' => LoyaltyReferralProgrammeResource::detailed($programme)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(SaveLoyaltyReferralProgrammeRequest $request): JsonResponse
    {
        try {
            $programme = $this->programmeService->create($this->currentWorkspace($request), $request->user(), $request->validated());

            return response()->json(['message' => 'Referral programme added.', 'data' => LoyaltyReferralProgrammeResource::detailed($programme)], 201);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function update(SaveLoyaltyReferralProgrammeRequest $request, int $id): JsonResponse
    {
        try {
            $programme = $this->programmeService->update($this->currentWorkspace($request), $request->user(), $id, $request->validated());

            return response()->json(['message' => 'Referral programme saved.', 'data' => LoyaltyReferralProgrammeResource::detailed($programme)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        try {
            $this->programmeService->delete($this->currentWorkspace($request), $id);

            return response()->json(['message' => 'Referral programme deleted.']);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function activate(Request $request, int $id): JsonResponse
    {
        try {
            $programme = $this->programmeService->activate($this->currentWorkspace($request), $request->user(), $id);

            return response()->json(['message' => 'Referral programme made active.', 'data' => LoyaltyReferralProgrammeResource::detailed($programme)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function pause(Request $request, int $id): JsonResponse
    {
        try {
            $programme = $this->programmeService->pause($this->currentWorkspace($request), $request->user(), $id);

            return response()->json(['message' => 'Referral programme paused.', 'data' => LoyaltyReferralProgrammeResource::detailed($programme)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function resume(Request $request, int $id): JsonResponse
    {
        try {
            $programme = $this->programmeService->resume($this->currentWorkspace($request), $request->user(), $id);

            return response()->json(['message' => 'Referral programme resumed.', 'data' => LoyaltyReferralProgrammeResource::detailed($programme)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function end(Request $request, int $id): JsonResponse
    {
        try {
            $programme = $this->programmeService->end($this->currentWorkspace($request), $request->user(), $id);

            return response()->json(['message' => 'Referral programme ended.', 'data' => LoyaltyReferralProgrammeResource::detailed($programme)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
