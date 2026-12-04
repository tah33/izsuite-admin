<?php

namespace App\Http\Controllers\Api;

use App\Enums\FileCollection;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Files\UploadSubscriptionAttachmentsRequest;
use App\Http\Resources\Files\WorkspaceFileResource;
use App\Services\Api\Files\RecordFileService;
use App\Services\Api\Subscriptions\CustomerSubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A customer subscription's attachments (Doc 20 Phase B2): kept with it - a
 * signed order form, the customer's own terms. A draft's are changed under
 * Create Subscriptions, an active one's under Edit Active Subscriptions.
 */
class CustomerSubscriptionAttachmentController extends Controller
{
    public function __construct(
        protected CustomerSubscriptionService $subscriptionService,
        protected RecordFileService $recordFileService,
    ) {}

    public function index(Request $request, int $id): JsonResponse
    {
        try {
            $subscription = $this->subscriptionService->find($this->currentWorkspace($request), $id);

            return response()->json([
                'data' => WorkspaceFileResource::collection($this->recordFileService->list($subscription, FileCollection::Attachments)),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(UploadSubscriptionAttachmentsRequest $request, int $id): JsonResponse
    {
        try {
            $workspace    = $this->currentWorkspace($request);
            $subscription = $this->subscriptionService->find($workspace, $id);

            $this->subscriptionService->authorizeFiles($workspace, $request->user(), $subscription);

            $files = $this->recordFileService->add($workspace, $subscription, FileCollection::Attachments, $request->uploads(), $request->field(), $this->subscriptionService->describe($subscription));

            return response()->json([
                'message' => $files->count() === 1 ? 'Attachment added.' : "{$files->count()} attachments added.",
                'data'    => WorkspaceFileResource::collection($files),
            ], 201);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function destroy(Request $request, int $id, int $fileId): JsonResponse
    {
        try {
            $workspace    = $this->currentWorkspace($request);
            $subscription = $this->subscriptionService->find($workspace, $id);

            $this->subscriptionService->authorizeFiles($workspace, $request->user(), $subscription);

            $file = $this->recordFileService->find($subscription, FileCollection::Attachments, $fileId);

            $this->recordFileService->remove($subscription, FileCollection::Attachments, $file, $this->subscriptionService->describe($subscription));

            return response()->json([
                'message' => 'Attachment removed.',
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
