<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Marketing\FollowUpFeedbackRequest;
use App\Http\Requests\Api\Marketing\ListFeedbackAnswersRequest;
use App\Http\Resources\Marketing\FeedbackAnswerDetailsResource;
use App\Http\Resources\Marketing\FeedbackAnswerResource;
use App\Http\Resources\Marketing\FeedbackOptionsResource;
use App\Http\Resources\Marketing\FeedbackScoresResource;
use App\Services\Api\Marketing\FeedbackAnswerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The feedback customers gave (Doc 21 section 21.29 - Phase I1a): the list, one in full, its scores, and what was done about it. */
class MarketingFeedbackController extends Controller
{
    public function __construct(
        protected FeedbackAnswerService $answerService,
    ) {}

    public function index(ListFeedbackAnswersRequest $request): JsonResponse
    {
        try {
            $page = $this->answerService->page($this->currentWorkspace($request), $request->validated());

            return response()->json([
                'data'       => FeedbackAnswerResource::collection($page->items()),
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
            return response()->json(['data' => new FeedbackOptionsResource($this->answerService->options($this->currentWorkspace($request)))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function summary(ListFeedbackAnswersRequest $request): JsonResponse
    {
        try {
            return response()->json(['data' => new FeedbackScoresResource($this->answerService->scores($this->currentWorkspace($request), $request->validated()))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function show(Request $request, int $id): JsonResponse
    {
        try {
            return response()->json(['data' => new FeedbackAnswerDetailsResource($this->answerService->find($this->currentWorkspace($request), $id))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function followUp(FollowUpFeedbackRequest $request, int $id): JsonResponse
    {
        try {
            $done   = $request->boolean('done');
            $answer = $this->answerService->followUp($this->currentWorkspace($request), $request->user(), $id, $done, $request->validated('note'));

            return response()->json(['message' => $done ? 'Marked as followed up.' : 'Marked as not followed up.', 'data' => new FeedbackAnswerDetailsResource($answer)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
