<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Subscriptions\CustomerPortalLinkResource;
use App\Services\Api\Subscriptions\CustomerPortalLinks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A subscription's customer's portal link (Doc 20 Phase H1, section 20.28),
 * from its page: whether it was sent and opened, Send Portal Link and
 * Revoke Portal Link. Under Send or Share Invoices, as a payment link is.
 */
class CustomerPortalLinkController extends Controller
{
    public function __construct(
        protected CustomerPortalLinks $portalLinks,
    ) {}

    public function show(Request $request, int $id): CustomerPortalLinkResource
    {
        try {
            return new CustomerPortalLinkResource($this->portalLinks->state($this->currentWorkspace($request), $id));

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function send(Request $request, int $id): JsonResponse
    {
        try {
            $state = $this->portalLinks->send($this->currentWorkspace($request), $id, $request->user());

            return response()->json([
                'message' => "E-mailed {$state['contact']->name} the link to their customer portal.",
                'data'    => new CustomerPortalLinkResource($state),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function revoke(Request $request, int $id): JsonResponse
    {
        try {
            $state = $this->portalLinks->revoke($this->currentWorkspace($request), $id, $request->user());

            return response()->json([
                'message' => 'Portal link revoked: it opens nothing more. Send it again for a new one.',
                'data'    => new CustomerPortalLinkResource($state),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
