<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Http\Requests\Frontend\AnswerFeedbackRequest;
use App\Services\Api\Marketing\FeedbackPages;
use Illuminate\Http\Response;

/**
 * The page a request for feedback opens (Doc 21 Phase I1a) - /feedback/{token}
 * - without signing in: its questions, answered once by its button, so a link
 * a mail scanner opens answers nothing. Kept out of search engines, other
 * sites' frames and referrer headers, as the unsubscribe page is; a link that
 * no longer works opens the page saying so.
 */
class PublicFeedbackController extends Controller
{
    private const HEADERS = [
        'X-Robots-Tag'            => 'noindex, nofollow',
        'Referrer-Policy'         => 'no-referrer',
        'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'",
        'Cache-Control'           => 'private, no-store',
    ];

    public function __construct(protected FeedbackPages $pages) {}

    public function show(string $token): Response
    {
        try {
            return $this->page($this->pages->page($token));

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(AnswerFeedbackRequest $request, string $token): Response
    {
        try {
            return $this->page($this->pages->answer($token, $request->validated()));

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** $page shown - or, for none, that the link no longer works. */
    private function page(?array $page): Response
    {
        return $page
            ? response(view('marketing.feedback', $page)->render(), 200, self::HEADERS)
            : response(view('documents.unavailable', ['portal' => true])->render(), 410, self::HEADERS);
    }
}
