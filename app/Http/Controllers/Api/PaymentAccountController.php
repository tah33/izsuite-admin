<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\PaymentAccounts\DeactivatePaymentAccountRequest;
use App\Http\Requests\Api\PaymentAccounts\SavePaymentAccountRequest;
use App\Http\Requests\Api\PaymentAccounts\SetDefaultAccountRequest;
use App\Http\Resources\PaymentAccounts\PaymentAccountResource;
use App\Http\Resources\Sales\TeamPersonResource;
use App\Services\Api\PaymentAccounts\PaymentAccountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentAccountController extends Controller
{
    public function __construct(
        protected PaymentAccountService $paymentAccountService,
    ) {}

    /** The business's payment accounts, alphabetical, with their recorded balances. Not paginated: a business has a handful. */
    public function index(Request $request): JsonResponse
    {
        try {
            return response()->json([
                'data' => PaymentAccountResource::collection($this->paymentAccountService->list($this->currentWorkspace($request))),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** The people who can be responsible for a cash account, for its form. */
    public function people(Request $request): JsonResponse
    {
        try {
            return response()->json([
                'data' => TeamPersonResource::collection($this->paymentAccountService->people($this->currentWorkspace($request))),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** One account with its recorded balance - its page. */
    public function show(Request $request, int $id): JsonResponse
    {
        try {
            return response()->json([
                'data' => new PaymentAccountResource($this->paymentAccountService->find($this->currentWorkspace($request), $id)),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(SavePaymentAccountRequest $request): JsonResponse
    {
        try {
            $account = $this->paymentAccountService->create($this->currentWorkspace($request), $request->validated());

            return response()->json([
                'message' => 'Payment account added successfully.',
                'data'    => new PaymentAccountResource($account),
            ], 201);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function update(SavePaymentAccountRequest $request, int $id): JsonResponse
    {
        try {
            $account = $this->paymentAccountService->update($this->currentWorkspace($request), $id, $request->validated());

            return response()->json([
                'message' => 'Payment account updated successfully.',
                'data'    => new PaymentAccountResource($account),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** Makes it the default receiving or payment account of its currency and location (Doc 05 section 8). */
    public function makeDefault(SetDefaultAccountRequest $request, int $id): JsonResponse
    {
        try {
            $for     = $request->validated('for');
            $account = $this->paymentAccountService->makeDefault($this->currentWorkspace($request), $id, $for);

            return response()->json([
                'message' => "{$account->name} is now the default {$for} account for {$account->currency}.",
                'data'    => new PaymentAccountResource($account),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function activate(Request $request, int $id): JsonResponse
    {
        try {
            $account = $this->paymentAccountService->activate($this->currentWorkspace($request), $id);

            return response()->json([
                'message' => 'Payment account restored successfully.',
                'data'    => new PaymentAccountResource($account),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** A default account names the accounts that take over its defaults, where another could. */
    public function deactivate(DeactivatePaymentAccountRequest $request, int $id): JsonResponse
    {
        try {
            $account = $this->paymentAccountService->deactivate($this->currentWorkspace($request), $id, $request->validated());

            return response()->json([
                'message' => 'Payment account archived successfully.',
                'data'    => new PaymentAccountResource($account),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        try {
            $this->paymentAccountService->delete($this->currentWorkspace($request), $id);

            return response()->json([
                'message' => 'Payment account deleted successfully.',
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
