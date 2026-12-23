<?php

namespace App\Http\Middleware;

use App\Services\Api\Ecommerce\StoreVisitor;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a store's visitor chose in its header (Doc 19 section 19.4): the
 * currency its prices are shown in, sent as X-Store-Currency and kept by
 * StoreVisitor for that request alone. One the store does not sell in
 * changes nothing: StorefrontPricing::terms().
 */
class ReadStoreChoices
{
    public function __construct(
        protected StoreVisitor $visitor,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $currency = strtoupper((string) $request->header('X-Store-Currency'));

        $this->visitor->chooseCurrency(preg_match('/^[A-Z]{3}$/', $currency) ? $currency : null);

        try {
            return $next($request);
        } finally {
            $this->visitor->chooseCurrency(null);
        }
    }
}
