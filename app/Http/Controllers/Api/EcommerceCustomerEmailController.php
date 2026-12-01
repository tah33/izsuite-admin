<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Ecommerce\SaveEcommerceCustomerEmailsRequest;
use App\Http\Resources\Ecommerce\EcommerceCustomerEmailsResource;
use App\Services\Api\Ecommerce\EcommerceCustomerEmailService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Settings → eCommerce's customer e-mails (Doc 19 Phase I5): which of an order's e-mails go to its customer, and the business's own words in each. */
class EcommerceCustomerEmailController extends Controller
{
    public function __construct(
        protected EcommerceCustomerEmailService $emails,
    ) {}

    public function show(Request $request): JsonResponse
    {
        try {
            return response()->json(['data' => new EcommerceCustomerEmailsResource($this->emails->list($this->currentWorkspace($request)))]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function update(SaveEcommerceCustomerEmailsRequest $request): JsonResponse
    {
        try {
            $emails = $this->emails->save($this->currentWorkspace($request), $request->validated('emails'));

            return response()->json(['message' => 'Customer e-mails saved.', 'data' => new EcommerceCustomerEmailsResource($emails)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
