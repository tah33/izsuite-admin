<?php

use App\Http\Controllers\Frontend\PageController;
use App\Http\Controllers\Frontend\PublicCampaignTrackingController;
use App\Http\Controllers\Frontend\PublicPortalController;
use App\Http\Controllers\Frontend\PublicDocumentController;
use App\Http\Controllers\Frontend\PublicFeedbackController;
use App\Http\Controllers\Frontend\PublicFeedbackLinkController;
use App\Http\Controllers\Frontend\PublicOptInConfirmationController;
use App\Http\Controllers\Frontend\PublicUnsubscribeController;
use Illuminate\Support\Facades\Route;

Route::get('/welcome', fn () => view('welcome'));

/*
|--------------------------------------------------------------------------
| Public dynamic pages (Terms, Privacy, etc.)
|--------------------------------------------------------------------------
*/
Route::get('/page/{slug}', [PageController::class, 'show'])->name('page.show');

// A privacy request's data export, by the signed link e-mailed to the person who asked (Doc 15 Phase G1).
Route::get('/privacy-exports/{id}', [\App\Http\Controllers\PrivacyExportController::class, 'download'])->whereNumber('id')->middleware(['signed', 'throttle:public-documents'])->name('privacy-exports.download');

/*
|--------------------------------------------------------------------------
| Secure document links (Doc 06 section 9): a customer opens a sales
| document, and downloads its PDF, without signing in
|--------------------------------------------------------------------------
*/
Route::middleware('throttle:public-documents')->prefix('d')->group(function () {
    Route::get('/{token}', [PublicDocumentController::class, 'show'])->where('token', '[A-Za-z0-9]{48}')->name('documents.public');
    Route::get('/{token}/pdf', [PublicDocumentController::class, 'pdf'])->where('token', '[A-Za-z0-9]{48}')->name('documents.public.pdf');

    // What the customer does through it, on the full Sales app (Doc 16 Phase G2): answer a quotation, and comment.
    Route::middleware('throttle:customer-responses')->group(function () {
        Route::post('/{token}/accept', [PublicDocumentController::class, 'accept'])->where('token', '[A-Za-z0-9]{48}')->name('documents.public.accept');
        Route::post('/{token}/reject', [PublicDocumentController::class, 'reject'])->where('token', '[A-Za-z0-9]{48}')->name('documents.public.reject');
        Route::post('/{token}/comment', [PublicDocumentController::class, 'comment'])->where('token', '[A-Za-z0-9]{48}')->name('documents.public.comment');

        // Doc 20 Phase G3a: the customer saying they paid a subscription's invoice - on Sales Lite too.
        Route::post('/{token}/payment', [PublicDocumentController::class, 'payment'])->where('token', '[A-Za-z0-9]{48}')->name('documents.public.payment');
    });
});
/*
|--------------------------------------------------------------------------
| The customer portal (Doc 20 Phase H1): a customer's subscriptions and
| invoices, without signing in - each invoice opening its own secure link
|--------------------------------------------------------------------------
*/
Route::middleware('throttle:public-documents')->prefix('portal')->group(function () {
    Route::get('/{token}', [PublicPortalController::class, 'show'])->where('token', '[A-Za-z0-9]{48}')->name('portal.show');
    Route::get('/{token}/invoices/{id}', [PublicPortalController::class, 'invoice'])->where('token', '[A-Za-z0-9]{48}')->whereNumber('id')->name('portal.invoice');
    // Doc 20 Phase H3: a subscription's confirmation, as a PDF.
    Route::get('/{token}/subscriptions/{id}/pdf', [PublicPortalController::class, 'subscription'])->where('token', '[A-Za-z0-9]{48}')->whereNumber('id')->name('portal.subscription');

    // Doc 20 Phase H2a: the customer's answers - a new price, a renewal.
    Route::middleware('throttle:customer-responses')->group(function () {
        Route::post('/{token}/subscriptions/{id}/changes/{changeId}/answer', [PublicPortalController::class, 'answer'])->where('token', '[A-Za-z0-9]{48}')->whereNumber(['id', 'changeId'])->name('portal.answer');
        Route::post('/{token}/subscriptions/{id}/renew', [PublicPortalController::class, 'renew'])->where('token', '[A-Za-z0-9]{48}')->whereNumber('id')->name('portal.renew');
        // Phase H2b: their cancellation.
        Route::post('/{token}/subscriptions/{id}/cancel', [PublicPortalController::class, 'cancel'])->where('token', '[A-Za-z0-9]{48}')->whereNumber('id')->name('portal.cancel');
    });
});

/*
|--------------------------------------------------------------------------
| Unsubscribing from a business's marketing e-mails (Doc 21 Phase A2b): the
| link in each one, asking first; its POST is also the one-click unsubscribe
| mail providers send (RFC 8058), so it takes no CSRF token (bootstrap/app.php)
|--------------------------------------------------------------------------
*/
Route::middleware('throttle:public-documents')->prefix('email/unsubscribe')->group(function () {
    Route::get('/{token}', [PublicUnsubscribeController::class, 'show'])->where('token', '[A-Za-z0-9]{48}')->name('marketing.unsubscribe');
    Route::post('/{token}', [PublicUnsubscribeController::class, 'unsubscribe'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:customer-responses')->name('marketing.unsubscribe.store');
});

/*
|--------------------------------------------------------------------------
| A campaign e-mail's open image and links (Doc 21 Phase D1, 21.16): each open
| and click counted, the reader sent on to the link the e-mail carried - only
| to that. Without the web group: no session, so no cookie set
|--------------------------------------------------------------------------
*/
Route::withoutMiddleware('web')->middleware('throttle:campaign-tracking')->prefix('m')->group(function () {
    Route::get('/o/{token}', [PublicCampaignTrackingController::class, 'open'])->where('token', '[A-Za-z0-9]{40}')->name('marketing.track.open');
    Route::get('/c/{token}/{n}', [PublicCampaignTrackingController::class, 'click'])->where(['token' => '[A-Za-z0-9]{40}', 'n' => '[0-9]{1,3}'])->name('marketing.track.click');
});

/*
|--------------------------------------------------------------------------
| Confirming a subscription to a business's marketing e-mails (Doc 21 Phase
| A2c): the link in the e-mail asking a customer who agreed online - asking
| first, its form with a CSRF token as the secure links' are
|--------------------------------------------------------------------------
*/
Route::middleware('throttle:public-documents')->prefix('email/confirm')->group(function () {
    Route::get('/{token}', [PublicOptInConfirmationController::class, 'show'])->where('token', '[A-Za-z0-9]{48}')->name('marketing.confirm');
    Route::post('/{token}', [PublicOptInConfirmationController::class, 'confirm'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:customer-responses')->name('marketing.confirm.store');
});

/*
|--------------------------------------------------------------------------
| Feedback a customer was asked for (Doc 21 Phase I1a, 21.29): the page the
| link in the e-mail opens, its questions answered once by its form, with a
| CSRF token as the secure links' are
|--------------------------------------------------------------------------
*/
Route::middleware('throttle:public-documents')->prefix('feedback')->group(function () {
    Route::get('/{token}', [PublicFeedbackController::class, 'show'])->where('token', '[A-Za-z0-9]{48}')->name('feedback.show');
    Route::post('/{token}', [PublicFeedbackController::class, 'store'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:customer-responses')->name('feedback.store');

    // Phase I2a: a feedback template's own link, for whoever opens it.
    Route::get('/l/{code}', [PublicFeedbackLinkController::class, 'show'])->where('code', '[A-Za-z0-9]{16}')->name('feedback.link.show');
    Route::post('/l/{code}', [PublicFeedbackLinkController::class, 'store'])->where('code', '[A-Za-z0-9]{16}')->middleware('throttle:feedback-links')->name('feedback.link.store');
});

Route::get('/', function () {
    if (auth()->check() && auth()->user()->isAdmin()) {
        return redirect()->route('admin.overview');
    }

    return redirect()->route('login');
})->name('home');

/*
|--------------------------------------------------------------------------
| Social Login Demo (development only)
|--------------------------------------------------------------------------
*/
Route::get('/social-login-demo', fn () => view('social-login-demo'))
    ->name('social-login-demo');

Route::get('/auth/linkedin/callback', fn () => view('social-login-callback'))
    ->name('social-login-demo.linkedin.callback');

require __DIR__.'/auth.php';
require __DIR__.'/admin.php';
