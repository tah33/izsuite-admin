<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Http\Requests\Frontend\AnswerPortalPriceRequest;
use App\Http\Requests\Frontend\CancelFromPortalRequest;
use App\Http\Requests\Frontend\RenewFromPortalRequest;
use App\Services\Api\Subscriptions\CustomerPortal;
use App\Services\Api\Subscriptions\CustomerPortalAnswers;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/**
 * The customer portal (Doc 20 Phase H1, section 20.28) - /portal/{token} -
 * without signing in: a customer's subscriptions and invoices, each invoice
 * opening its own secure link. Kept out of search engines, other sites'
 * frames and referrer headers, as a document's page is; a link that no
 * longer works opens a page saying so. Phase H2a: what the customer
 * answers there - a new price, a renewal - goes back to it, said beside it.
 */
class PublicPortalController extends Controller
{
    private const HEADERS = [
        'X-Robots-Tag'            => 'noindex, nofollow',
        'Referrer-Policy'         => 'no-referrer',
        'Content-Security-Policy' => "default-src 'none'; img-src data:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'",
        'Cache-Control'           => 'private, no-store',
    ];

    public function __construct(
        protected CustomerPortal $portal,
        protected CustomerPortalAnswers $answers,
    ) {}

    public function show(string $token): Response
    {
        try {
            $page = $this->portal->page($token);

            return $page ? response($page, 200, self::HEADERS) : $this->unavailable();

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** One of their invoices: on to its own secure link. */
    public function invoice(string $token, int $id): BaseResponse
    {
        try {
            $url = $this->portal->invoice($token, $id);

            return $url ? redirect()->away($url)->withHeaders(self::HEADERS) : $this->unavailable();

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** Phase H3: their subscription $id's confirmation, as a PDF to save. */
    public function subscription(string $token, int $id): BaseResponse
    {
        try {
            $made = $this->portal->subscription($token, $id);

            return $made ? $this->pdfResponse($made[0], $made[1], true)->withHeaders(self::HEADERS) : $this->unavailable();

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** Phase H2a: their answer to a new price of their subscription $id. */
    public function answer(AnswerPortalPriceRequest $request, string $token, int $id, int $changeId): BaseResponse
    {
        try {
            $said = $this->answers->answerPrice($token, $id, $changeId, $request->validated('answer'), $request->validated('name'));

            return $said ? $this->back($token, $id, $said) : $this->unavailable();

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** Phase H2a: their confirmation of the next term of their subscription $id. */
    public function renew(RenewFromPortalRequest $request, string $token, int $id): BaseResponse
    {
        try {
            $said = $this->answers->renew($token, $id, $request->validated('name'));

            return $said ? $this->back($token, $id, $said) : $this->unavailable();

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** Phase H2b: their cancellation of their subscription $id. */
    public function cancel(CancelFromPortalRequest $request, string $token, int $id): BaseResponse
    {
        try {
            $said = $this->answers->cancel($token, $id, $request->validated('name'), $request->validated('reason'));

            return $said ? $this->back($token, $id, $said) : $this->unavailable();

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /**
     * Back to the portal at subscription $id, saying how their answer went.
     *
     * @param  array{0: bool, 1: string}  $said
     */
    private function back(string $token, int $id, array $said): RedirectResponse
    {
        return redirect()->to(route('portal.show', $token)."#subscription-{$id}")
            ->with('portal_said', ['anchor' => "subscription-{$id}", 'done' => $said[0], 'message' => $said[1]])
            ->withHeaders(self::HEADERS);
    }

    private function unavailable(): Response
    {
        return response(view('documents.unavailable', ['portal' => true])->render(), 410, self::HEADERS);
    }
}
