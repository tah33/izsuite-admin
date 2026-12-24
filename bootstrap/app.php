<?php

use App\Http\Middleware\AdminMiddleware;
use App\Http\Middleware\CheckEmailVerified;
use App\Http\Middleware\ConvertAdminRedirectsToJson;
use App\Http\Middleware\EnsureAnyAppActive;
use App\Http\Middleware\EnsureAppActive;
use App\Http\Middleware\EnsureCrmUsesLeads;
use App\Http\Middleware\EnsureIdempotent;
use App\Http\Middleware\EnsurePermission;
use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\EnsureSalesKindEdition;
use App\Http\Middleware\EnsureStoreCustomer;
use App\Http\Middleware\LogApiWriteActivity;
use App\Http\Middleware\PermissionCheckMiddleware;
use App\Http\Middleware\ReadStoreChoices;
use App\Http\Middleware\ResolveWorkspace;
use App\Http\Middleware\SetSessionLocale;
use App\Http\Middleware\SetUserTimezone;
use App\Http\Middleware\SkipActivityLog;
use App\Http\Middleware\SupportSessionGuard;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The app runs behind host nginx, which itself sits behind Cloudflare,
        // so every request arrives from 127.0.0.1 over plain HTTP. Without
        // this Laravel builds URLs from what it sees rather than from
        // X-Forwarded-Proto: `https://api.izsuite.com/` redirects to
        // `http://api.izsuite.com/login`, and password-reset links go out as
        // http://. Cloudflare's Always Use HTTPS masks it by bouncing the
        // request back, which just turns one redirect into three.
        //
        // `*` is safe here because nothing reaches the app except through our
        // own nginx on loopback.
        $middleware->trustProxies(at: '*');

        $middleware->alias([
            'admin'      => AdminMiddleware::class,
            'permission' => PermissionCheckMiddleware::class,
            'role'       => EnsureRole::class,
            'verified'   => CheckEmailVerified::class,
            'workspace'  => ResolveWorkspace::class,
            'app'        => EnsureAppActive::class,
            // What more than one app brings: sales teams, the full Sales app's and CRM's (Doc 17 Phase A2).
            'app.any'    => EnsureAnyAppActive::class,
            'access'     => EnsurePermission::class,
            // A sales order is the full Sales app's: on Sales Lite it is only read (Doc 16 Phase B).
            'sales.kind' => EnsureSalesKindEdition::class,
            // A create sent twice makes one record (Doc 14 Phase A).
            'idempotent' => EnsureIdempotent::class,
            // A POST that changes nothing in the business - totals, a quote, a preview: no Activity Log entry.
            'unlogged'   => SkipActivityLog::class,
            // Leads change only while Settings > CRM works with them (Doc 17 Phase B1).
            'crm.leads'  => EnsureCrmUsesLeads::class,
            // A storefront customer's own routes, by their own sign-in (Doc 19 Phase E1).
            'store.customer' => EnsureStoreCustomer::class,
            // What a store's visitor chose in its header: the currency of its prices, and its language (Doc 19 section 19.4).
            'store.choices'  => ReadStoreChoices::class,
        ]);

        // Doc 21 Phase A2b: mail providers' one-click unsubscribe (RFC 8058) posts with no CSRF token; the link's own token is the secret.
        $middleware->validateCsrfTokens(except: ['email/unsubscribe/*']);

        $middleware->web(append: [
            SetUserTimezone::class,
            SetSessionLocale::class,
            ConvertAdminRedirectsToJson::class,
        ]);

        $middleware->api(append: [
            SetUserTimezone::class,
            // A support session's requests, held to what it may do (Doc 15 section 15.22).
            SupportSessionGuard::class,
            LogApiWriteActivity::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'message' => $e->getMessage() ?: __('Resource not found.'),
                ], 404);
            }
        });

        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            if ($e instanceof HttpResponseException) {
                return $e->getResponse();
            }

            if ($e instanceof ValidationException) {
                return response()->json([
                    'message' => $e->getMessage() ?: __('The given data was invalid.'),
                    'errors'  => $e->errors(),
                ], $e->status);
            }

            if ($e instanceof AuthenticationException) {
                return response()->json([
                    'message' => 'Unauthenticated.',
                ], 401);
            }

            $status  = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500;
            $message = $e->getMessage();

            if (! is_string($message) || trim($message) === '') {
                $message = $status >= 500 ? __('Server error.') : __('Request failed.');
            }

            // Doc 19 section 19.4: to a store's customer, in their language.
            if ($e instanceof ThrottleRequestsException) {
                $message = __($e->getMessage() ?: 'Too Many Attempts.');
            }

            $payload = [
                'message' => $message,
            ];

            if (config('app.debug')) {
                $payload['exception'] = class_basename($e);
                $payload['file']      = $e->getFile();
                $payload['line']      = $e->getLine();
            }

            return response()->json($payload, $status);
        });
    })->create();
