<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Loyalty\ListLoyaltyProgrammesRequest;
use App\Http\Requests\Api\Loyalty\SaveLoyaltyProgrammeRequest;
use App\Http\Resources\Loyalty\LoyaltyProgrammeOptionsResource;
use App\Http\Resources\Loyalty\LoyaltyProgrammeResource;
use App\Services\Api\Loyalty\LoyaltyProgrammeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Loyalty's programmes (Doc 21 Phase F1a, 21.20 and 21.22): listed and seen
 * under View Loyalty; added, changed, deleted, made active, paused, resumed,
 * ended and archived under Manage Loyalty Programmes. Each for every
 * location, or for some of the user's.
 */
class LoyaltyProgrammeController extends Controller
{
    public function __construct(
        protected LoyaltyProgrammeService $programmeService,
    ) {}

    public function index(ListLoyaltyProgrammesRequest $request): JsonResponse
    {
        try {
            $page = $this->programmeService->list($this->currentWorkspace($request), $request->validated());

            return response()->json([
                'data'       => LoyaltyProgrammeResource::collection($page->items()),
                'pagination' => slim_pagination($page),
            ]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** What a programme is made from: the user's locations, the customer groups, the sales channels, the categories and brands. */
    public function options(Request $request): JsonResponse
    {
        try {
            $options = $this->programmeService->options($this->currentWorkspace($request));

            return response()->json(['data' => new LoyaltyProgrammeOptionsResource($options)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function show(Request $request, int $id): JsonResponse
    {
        try {
            $programme = $this->programmeService->find($this->currentWorkspace($request), $id);

            return response()->json(['data' => LoyaltyProgrammeResource::detailed($programme)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(SaveLoyaltyProgrammeRequest $request): JsonResponse
    {
        try {
            $programme = $this->programmeService->create($this->currentWorkspace($request), $request->user(), $request->validated());

            return response()->json(['message' => 'Loyalty programme added, as a draft.', 'data' => LoyaltyProgrammeResource::detailed($programme)], 201);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function update(SaveLoyaltyProgrammeRequest $request, int $id): JsonResponse
    {
        try {
            $programme = $this->programmeService->update($this->currentWorkspace($request), $request->user(), $id, $request->validated());

            return response()->json(['message' => 'Loyalty programme saved.', 'data' => LoyaltyProgrammeResource::detailed($programme)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        try {
            $this->programmeService->delete($this->currentWorkspace($request), $id);

            return response()->json(['message' => 'Loyalty programme deleted.']);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function activate(Request $request, int $id): JsonResponse
    {
        try {
            $programme = $this->programmeService->activate($this->currentWorkspace($request), $request->user(), $id);

            return response()->json(['message' => 'Loyalty programme active: it issues points from its first day.', 'data' => LoyaltyProgrammeResource::detailed($programme)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function pause(Request $request, int $id): JsonResponse
    {
        try {
            $programme = $this->programmeService->pause($this->currentWorkspace($request), $request->user(), $id);

            return response()->json(['message' => 'Loyalty programme paused: it issues no points until it is resumed.', 'data' => LoyaltyProgrammeResource::detailed($programme)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function resume(Request $request, int $id): JsonResponse
    {
        try {
            $programme = $this->programmeService->resume($this->currentWorkspace($request), $request->user(), $id);

            return response()->json(['message' => 'Loyalty programme resumed: it issues points again.', 'data' => LoyaltyProgrammeResource::detailed($programme)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function end(Request $request, int $id): JsonResponse
    {
        try {
            $programme = $this->programmeService->end($this->currentWorkspace($request), $request->user(), $id);

            return response()->json(['message' => 'Loyalty programme ended: it issues no more points.', 'data' => LoyaltyProgrammeResource::detailed($programme)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function archive(Request $request, int $id): JsonResponse
    {
        try {
            $programme = $this->programmeService->archive($this->currentWorkspace($request), $request->user(), $id);

            return response()->json(['message' => 'Loyalty programme archived.', 'data' => LoyaltyProgrammeResource::detailed($programme)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
