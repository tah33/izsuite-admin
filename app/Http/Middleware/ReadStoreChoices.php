<?php

namespace App\Http\Middleware;

use App\Services\Api\Ecommerce\StoreVisitor;
use App\Support\StoreLanguage;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a store's visitor chose in its header (Doc 19 section 19.4), kept by
 * StoreVisitor for that request alone:
 *
 * - the currency its prices are shown in, sent as X-Store-Currency. One the
 *   store does not sell in changes nothing: StorefrontPricing::terms();
 * - the language they read it in, sent as X-Store-Language: what the request
 *   is answered with is said in it (StoreLanguage).
 */
class ReadStoreChoices
{
    public function __construct(
        protected StoreVisitor $visitor,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $currency = strtoupper((string) $request->header('X-Store-Currency'));
        $language = strtolower((string) $request->header('X-Store-Language'));

        $this->visitor->chooseCurrency(preg_match('/^[A-Z]{3}$/', $currency) ? $currency : null);
        $this->visitor->chooseLanguage(in_array($language, StoreLanguage::SPOKEN, true) ? $language : null);

        try {
            return StoreLanguage::speak($this->visitor->language(), fn () => $next($request));
        } finally {
            $this->visitor->chooseCurrency(null);
            $this->visitor->chooseLanguage(null);
        }
    }
}
