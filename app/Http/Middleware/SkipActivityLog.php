<?php

namespace App\Http\Middleware;

use App\Services\Shared\ActivityLogService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Marks a route that changes nothing in the business though it is not a GET -
 * a form's totals, a quote, a preview, a notification read - as `unlogged`:
 * LogApiWriteActivity writes no entry for it. An entry its service writes by
 * name (a gift card's balance checked) is kept.
 *
 * A route that does change something, but not every time - a save of what was
 * there already - is not marked: its service says so for that request
 * (ActivityLogService::skipForThisRequest()).
 */
class SkipActivityLog
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        ActivityLogService::skipForThisRequest();

        return $next($request);
    }
}
