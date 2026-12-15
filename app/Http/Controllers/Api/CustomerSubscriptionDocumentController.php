<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Sales\SendDocumentEmailRequest;
use App\Http\Resources\Sales\EmailDraftResource;
use App\Http\Resources\Subscriptions\CustomerSubscriptionResource;
use App\Services\Api\Subscriptions\CustomerSubscriptionDocuments;
use App\Services\Api\Subscriptions\CustomerSubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * A subscription's confirmation (Doc 20 Phase H3, section 20.29), from its
 * page: its PDF - seen under View Subscriptions, ?download=1 to save it -
 * and e-mailed with it to its customer under Send or Share Invoices, as its
 * portal link is.
 */
class CustomerSubscriptionDocumentController extends Controller
{
    public function __construct(
        protected CustomerSubscriptionDocuments $documents,
        protected CustomerSubscriptionService $subscriptionService,
    ) {}

    public function pdf(Request $request, int $id): Response
    {
        try {
            [$filename, $pdf] = $this->documents->pdf($this->currentWorkspace($request), $id);

            return $this->pdfResponse($filename, $pdf, $request->boolean('download'));

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function emailDraft(Request $request, int $id): JsonResponse
    {
        try {
            return response()->json([
                'data' => new EmailDraftResource($this->documents->emailDraft($this->currentWorkspace($request), $id)),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function email(SendDocumentEmailRequest $request, int $id): JsonResponse
    {
        try {
            $workspace    = $this->currentWorkspace($request);
            $subscription = $this->documents->email($workspace, $id, $request->user(), $request->validated());

            return response()->json([
                'message' => "Email on its way: subscription {$subscription->number}'s confirmation.",
                'data'    => new CustomerSubscriptionResource($subscription, $this->subscriptionService->schedule($workspace, $subscription)),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
