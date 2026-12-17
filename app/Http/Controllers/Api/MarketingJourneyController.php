<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Marketing\ListMarketingJourneyEnrolmentsRequest;
use App\Http\Requests\Api\Marketing\ListMarketingJourneysRequest;
use App\Http\Requests\Api\Marketing\SaveMarketingJourneyRequest;
use App\Http\Resources\Marketing\MarketingJourneyEnrolmentResource;
use App\Http\Resources\Marketing\MarketingJourneyOptionsResource;
use App\Http\Resources\Marketing\MarketingJourneyResource;
use App\Services\Api\Marketing\MarketingJourneyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Marketing's engagement journeys (Doc 21 Phase E1, 21.19): listed and seen,
 * with who went into each, under View Marketing; added, changed, deleted,
 * made active, paused, resumed, completed and archived under Manage
 * Journeys. Each at the locations the user may use.
 */
class MarketingJourneyController extends Controller
{
    public function __construct(
        protected MarketingJourneyService $journeyService,
    ) {}

    public function index(ListMarketingJourneysRequest $request): JsonResponse
    {
        try {
            $page = $this->journeyService->list($this->currentWorkspace($request), $request->validated());

            return response()->json([
                'data'       => MarketingJourneyResource::collection($page->items()),
                'pagination' => slim_pagination($page),
            ]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** What a journey is made from: the templates, consent purposes, customer groups and locations to choose from. */
    public function options(Request $request): JsonResponse
    {
        try {
            $options = $this->journeyService->options($this->currentWorkspace($request));

            return response()->json(['data' => new MarketingJourneyOptionsResource($options)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function show(Request $request, int $id): JsonResponse
    {
        try {
            $journey = $this->journeyService->find($this->currentWorkspace($request), $id);

            return response()->json(['data' => MarketingJourneyResource::detailed($journey)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(SaveMarketingJourneyRequest $request): JsonResponse
    {
        try {
            $journey = $this->journeyService->create($this->currentWorkspace($request), $request->user(), $request->validated());

            return response()->json(['message' => 'Journey added, as a draft.', 'data' => MarketingJourneyResource::detailed($journey)], 201);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function update(SaveMarketingJourneyRequest $request, int $id): JsonResponse
    {
        try {
            $journey = $this->journeyService->update($this->currentWorkspace($request), $request->user(), $id, $request->validated());

            return response()->json(['message' => 'Journey saved.', 'data' => MarketingJourneyResource::detailed($journey)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        try {
            $this->journeyService->delete($this->currentWorkspace($request), $id);

            return response()->json(['message' => 'Journey deleted.']);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function activate(Request $request, int $id): JsonResponse
    {
        try {
            $journey = $this->journeyService->activate($this->currentWorkspace($request), $request->user(), $id);

            return response()->json(['message' => 'Journey active: what happens from now enters contacts.', 'data' => MarketingJourneyResource::detailed($journey)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function pause(Request $request, int $id): JsonResponse
    {
        try {
            $journey = $this->journeyService->pause($this->currentWorkspace($request), $request->user(), $id);

            return response()->json(['message' => 'Journey paused.', 'data' => MarketingJourneyResource::detailed($journey)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function resume(Request $request, int $id): JsonResponse
    {
        try {
            $journey = $this->journeyService->resume($this->currentWorkspace($request), $request->user(), $id);

            return response()->json(['message' => 'Journey resumed.', 'data' => MarketingJourneyResource::detailed($journey)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function complete(Request $request, int $id): JsonResponse
    {
        try {
            $journey = $this->journeyService->complete($this->currentWorkspace($request), $request->user(), $id);

            return response()->json(['message' => 'Journey completed: no one else enters it.', 'data' => MarketingJourneyResource::detailed($journey)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function archive(Request $request, int $id): JsonResponse
    {
        try {
            $journey = $this->journeyService->archive($this->currentWorkspace($request), $request->user(), $id);

            return response()->json(['message' => 'Journey archived.', 'data' => MarketingJourneyResource::detailed($journey)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** A page of who went into journey $id. */
    public function enrolments(ListMarketingJourneyEnrolmentsRequest $request, int $id): JsonResponse
    {
        try {
            $page = $this->journeyService->enrolments($this->currentWorkspace($request), $id, $request->validated());

            return response()->json([
                'data'       => MarketingJourneyEnrolmentResource::collection($page->items()),
                'pagination' => slim_pagination($page),
            ]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
