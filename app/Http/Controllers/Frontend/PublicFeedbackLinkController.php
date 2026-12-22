<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Http\Requests\Frontend\AnswerFeedbackLinkRequest;
use App\Services\Api\Marketing\FeedbackLinkPages;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The page of a feedback template's own link (Doc 21 Phase I2a) -
 * /feedback/l/{code} - for whoever opens it, without signing in. Kept out of
 * search engines and other sites' frames, as a request's page is. A browser
 * that answered is remembered for a day by a cookie, so a page opened again
 * says so instead of asking anew; one that does not work says so too.
 */
class PublicFeedbackLinkController extends Controller
{
    private const HEADERS = [
        'X-Robots-Tag'            => 'noindex, nofollow',
        'Referrer-Policy'         => 'no-referrer',
        'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'",
        'Cache-Control'           => 'private, no-store',
    ];

    /** How long a browser that answered is remembered, in minutes: a day. */
    private const REMEMBERED = 1440;

    public function __construct(protected FeedbackLinkPages $pages) {}

    public function show(Request $request, string $code): Response
    {
        try {
            return $this->page($this->pages->page($code, $request->hasCookie($this->cookie($code))));

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(AnswerFeedbackLinkRequest $request, string $code): Response
    {
        try {
            $page = $this->pages->answer($code, $request->validated(), $request->hasCookie($this->cookie($code)));

            return $page ? $this->page($page)->withCookie(cookie($this->cookie($code), '1', self::REMEMBERED, "/feedback/l/{$code}")) : $this->page(null);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    private function cookie(string $code): string
    {
        return "feedback_{$code}";
    }

    /** $page shown - or, for none, that the link does not work. */
    private function page(?array $page): Response
    {
        return $page
            ? response(view('marketing.feedback', $page)->render(), 200, self::HEADERS)
            : response(view('documents.unavailable', ['portal' => true])->render(), 410, self::HEADERS);
    }
}
