<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Subscriptions\CloseCustomerUsageRequest;
use App\Http\Requests\Api\Subscriptions\ListCustomerUsageRequest;
use App\Http\Requests\Api\Subscriptions\RecordCustomerUsageRequest;
use App\Http\Resources\Subscriptions\CustomerUsagePeriodResource;
use App\Http\Resources\Subscriptions\CustomerUsageRecordResource;
use App\Models\User\CustomerUsageRecord;
use App\Services\Api\Subscriptions\CustomerUsagePeriods;
use App\Services\Api\Subscriptions\CustomerUsageRecords;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Usage records (Doc 20 Phase F1): the Usage page; a subscription's usage by
 * billing period (its Usage card); its usage recorded under Record Usage;
 * and usage approved, rejected or reversed under Approve Usage.
 */
class CustomerUsageRecordController extends Controller
{
    /** A subscription's Usage card shows this many billing periods a page. */
    private const PERIODS_A_PAGE = 6;

    public function __construct(
        protected CustomerUsageRecords $usage,
        protected CustomerUsagePeriods $periods,
    ) {}

    public function index(ListCustomerUsageRequest $request): JsonResponse
    {
        try {
            $records = $this->usage->list($this->currentWorkspace($request), $request->validated(), requested_per_page());

            return response()->json([
                'data'       => CustomerUsageRecordResource::collection($records->items()),
                'pagination' => slim_pagination($records),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function periods(Request $request, int $id): JsonResponse
    {
        try {
            $periods = $this->periods->of($this->currentWorkspace($request), $id, self::PERIODS_A_PAGE, max(1, $request->integer('page', 1)));

            return response()->json([
                'data'       => CustomerUsagePeriodResource::collection($periods->items()),
                'pagination' => slim_pagination($periods),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(RecordCustomerUsageRequest $request, int $id): JsonResponse
    {
        try {
            $record = $this->usage->record($this->currentWorkspace($request), $id, $request->user(), $request->validated());

            return response()->json([
                'message' => $record->isPending()
                    ? "{$this->named($record)} recorded, waiting for approval: it counts once someone who may approve usage approves it."
                    : "{$this->named($record)} recorded.",
                'data'    => new CustomerUsageRecordResource($record),
            ], 201);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        try {
            $record = $this->usage->approve($this->currentWorkspace($request), $id, $request->user());

            return response()->json(['message' => "{$this->named($record)} approved: it counts.", 'data' => new CustomerUsageRecordResource($record)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function reject(CloseCustomerUsageRequest $request, int $id): JsonResponse
    {
        try {
            $record = $this->usage->reject($this->currentWorkspace($request), $id, $request->user(), $request->validated('reason'));

            return response()->json(['message' => "{$this->named($record)} rejected: it does not count.", 'data' => new CustomerUsageRecordResource($record)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function reverse(CloseCustomerUsageRequest $request, int $id): JsonResponse
    {
        try {
            $record = $this->usage->reverse($this->currentWorkspace($request), $id, $request->user(), $request->validated('reason'));

            return response()->json(['message' => "{$this->named($record)} reversed: it no longer counts.", 'data' => new CustomerUsageRecordResource($record)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** "Usage 3 of SUB-00001". */
    private function named(CustomerUsageRecord $record): string
    {
        return "Usage {$record->number} of {$record->subscription->number}";
    }
}
