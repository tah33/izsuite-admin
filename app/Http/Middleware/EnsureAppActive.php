<?php

namespace App\Http\Middleware;

use App\Enums\Edition;
use App\Services\User\Apps\WorkspaceApps;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards an app's API routes. Hiding a menu item is not security; this is.
 *
 *   Route::middleware('app:sales')        Sales Lite or Sales
 *   Route::middleware('app:sales,full')   Sales only
 *   Route::middleware('app:sales,full,records')   Sales only; what it made is still read on Sales Lite
 *
 * An app that is on at the edition needed passes. A family that was on before
 * and is now off still lets its records be read - GET and HEAD only - and
 * everything else is a 403. A family on at a lower edition does not open the
 * higher edition's routes even for reading: what only Full shows stays stored,
 * but is not available through Lite (Doc 01 section 9) - but for the records
 * the full edition made while it was on (Doc 16 section 16.2).
 *
 * Runs after `workspace`, which picks the business.
 */
class EnsureAppActive
{
    public function handle(Request $request, Closure $next, string $family, string $min = 'lite', string $kept = ''): Response
    {
        $workspace = $request->attributes->get('workspace');

        abort_if($workspace === null, 403, 'This app is not turned on for your business.');

        $apps = WorkspaceApps::for($workspace);

        if ($apps->has($family, Edition::from($min))) {
            return $next($request);
        }

        $before = $apps->activeEdition($family) === null ? $apps->hasHistory($family) : $kept === 'records' && $apps->hadFull($family);

        if ($before && $request->isMethodSafe()) {
            return $next($request);
        }

        abort(403, 'This app is not turned on for your business.');
    }
}
