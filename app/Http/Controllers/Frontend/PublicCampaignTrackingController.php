<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Services\Api\Marketing\MarketingEngagementTracking;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * A campaign e-mail's open image and links (Doc 21 Phase D1, 21.16) -
 * /m/o/{token} and /m/c/{token}/{n} - at the API's own address. The image
 * is a transparent 1x1 GIF, never cached so each open reaches it, and comes
 * back for any token; a link goes on to the address its e-mail carried, and
 * a link never made opens the page saying it is no longer available. Kept
 * out of search engines and referrer headers.
 */
class PublicCampaignTrackingController extends Controller
{
    /** A transparent 1x1 GIF. */
    private const PIXEL = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

    private const HEADERS = [
        'X-Robots-Tag'    => 'noindex, nofollow',
        'Referrer-Policy' => 'no-referrer',
        'Cache-Control'   => 'private, no-store, max-age=0',
    ];

    public function __construct(protected MarketingEngagementTracking $tracking) {}

    public function open(string $token): Response
    {
        try {
            $this->tracking->opened($token);

            return response(base64_decode(self::PIXEL), 200, [...self::HEADERS, 'Content-Type' => 'image/gif']);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function click(string $token, string $n): RedirectResponse|Response
    {
        try {
            $url = $this->tracking->clicked($token, (int) $n);

            return $url !== null
                ? redirect()->away($url, 302, self::HEADERS)
                : response(view('documents.unavailable', ['portal' => true])->render(), 404, self::HEADERS);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
