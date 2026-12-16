<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Services\Api\Marketing\MarketingUnsubscribeLinks;
use Illuminate\Http\Response;

/**
 * Unsubscribing from a business's marketing e-mails (Doc 21 Phase A2b) -
 * /email/unsubscribe/{token} - without signing in: the page asks first, and
 * its button, or a mail provider's one-click unsubscribe (RFC 8058) posting
 * to the same address, unsubscribes. Kept out of search engines, other
 * sites' frames and referrer headers, as the customer portal is; a token
 * never made opens the page saying the link no longer works.
 */
class PublicUnsubscribeController extends Controller
{
    private const HEADERS = [
        'X-Robots-Tag'            => 'noindex, nofollow',
        'Referrer-Policy'         => 'no-referrer',
        'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'",
        'Cache-Control'           => 'private, no-store',
    ];

    public function __construct(protected MarketingUnsubscribeLinks $links) {}

    public function show(string $token): Response
    {
        try {
            $page = $this->links->page($token);

            return $page ? response(view('marketing.unsubscribe', $page)->render(), 200, self::HEADERS) : $this->unavailable();

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function unsubscribe(string $token): Response
    {
        try {
            $page = $this->links->unsubscribe($token);

            return $page ? response(view('marketing.unsubscribe', $page)->render(), 200, self::HEADERS) : $this->unavailable();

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
