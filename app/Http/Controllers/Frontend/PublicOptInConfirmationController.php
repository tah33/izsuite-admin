<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Services\Api\Marketing\MarketingOptInConfirmations;
use Illuminate\Http\Response;

/**
 * Confirming a subscription to a business's marketing e-mails (Doc 21
 * Phase A2c) - /email/confirm/{token} - without signing in: the page asks
 * first, and its button confirms. Kept out of search engines, other sites'
 * frames and referrer headers, as the unsubscribe page is; a link that no
 * longer works opens the page saying so.
 */
class PublicOptInConfirmationController extends Controller
{
    private const HEADERS = [
        'X-Robots-Tag'            => 'noindex, nofollow',
        'Referrer-Policy'         => 'no-referrer',
        'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'",
        'Cache-Control'           => 'private, no-store',
    ];

    public function __construct(protected MarketingOptInConfirmations $confirmations) {}

    public function show(string $token): Response
    {
        try {
            $page = $this->confirmations->page($token);

            return $page ? response(view('marketing.confirm', $page)->render(), 200, self::HEADERS) : $this->unavailable();

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function confirm(string $token): Response
    {
        try {
            $page = $this->confirmations->confirm($token);

            return $page ? response(view('marketing.confirm', $page)->render(), 200, self::HEADERS) : $this->unavailable();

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
