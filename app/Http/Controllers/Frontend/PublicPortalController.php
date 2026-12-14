<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Services\Api\Subscriptions\CustomerPortal;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/**
 * The customer portal (Doc 20 Phase H1, section 20.28) - /portal/{token} -
 * without signing in: a customer's subscriptions and invoices, each invoice
 * opening its own secure link. Kept out of search engines, other sites'
 * frames and referrer headers, as a document's page is; a link that no
 * longer works opens a page saying so.
 */
class PublicPortalController extends Controller
{
    private const HEADERS = [
        'X-Robots-Tag'            => 'noindex, nofollow',
        'Referrer-Policy'         => 'no-referrer',
        'Content-Security-Policy' => "default-src 'none'; img-src data:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
        'Cache-Control'           => 'private, no-store',
    ];

    public function __construct(
        protected CustomerPortal $portal,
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

    private function unavailable(): Response
    {
        return response(view('documents.unavailable', ['portal' => true])->render(), 410, self::HEADERS);
    }
}
