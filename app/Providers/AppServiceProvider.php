<?php

namespace App\Providers;

use App\Events\RecruiterNotificationRequested;
use App\Listeners\QueueRecruiterNotification;
use App\Services\Api\Ecommerce\StoreVisitor;
use App\Services\Billing\Payments\CardGateway;
use App\Services\Billing\Payments\StripeGateway;
use App\Support\CountryDirectory;
use App\View\Composers\AdminAnnouncementsComposer;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Card payments go through Stripe (Doc 13 Phase D2); another provider would be bound here.
        $this->app->bind(CardGateway::class, StripeGateway::class);

        // The countries, read once per request or queued job (Doc 15 Phase F3a).
        $this->app->scoped(CountryDirectory::class);

        // Who a storefront's request is from - a visitor, or its signed-in customer (Doc 19 Phase E3).
        $this->app->scoped(StoreVisitor::class);
    }

    public function boot(): void
    {
        Event::listen(RecruiterNotificationRequested::class, QueueRecruiterNotification::class);

        // The announcements for izSuite's admins, above every admin page (Doc 15 Phase F1).
        View::composer('layouts.admin', AdminAnnouncementsComposer::class);

        $this->configurePasswordPolicy();
        $this->configureRateLimiters();
    }

    /**
     * One password policy for the whole product.
     *
     * Every place a password is set - admin profile, staff create and update,
     * and API registration - validates with Password::defaults(), so this is
     * the single place to loosen or tighten the rules.
     *
     * Only setting a password is gated. Existing accounts keep signing in with
     * what they have and are held to the policy the next time they change it.
     */
    private function configurePasswordPolicy(): void
    {
        Password::defaults(fn () => Password::min(8)->mixedCase()->numbers()->symbols());
    }

    /**
     * One bucket per auth endpoint.
     *
     * A bare `throttle:10,1` looks per-route but is not: for a guest, Laravel
     * builds the signature from the domain and IP alone - the route is never in
     * it - so every unauthenticated endpoint using that syntax shares a single
     * counter. Login and register would then eat each other's budget: create a
     * few accounts and you are locked out of signing in, with a 429 that blames
     * the wrong endpoint.
     *
     * Naming the limiter lets each one key itself, which is what keeps them
     * independent.
     */
    private function configureRateLimiters(): void
    {
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(10)->by('login|'.$request->ip()));

        RateLimiter::for('register', fn (Request $request) => Limit::perMinute(10)->by('register|'.$request->ip()));

        // An invitation's link carries a secret: opened, accepted or used to make
        // an account, each try is counted, on its own budget.
        RateLimiter::for('invitations', fn (Request $request) => Limit::perMinute(30)->by('invitations|'.$request->ip()));

        // Two ceilings, because one alone is easy to walk around: the IP limit
        // stops a fast burst, the per-address limit stops a slow grind through
        // the code space from a pool of addresses.
        RateLimiter::for('verify-email', fn (Request $request) => [
            Limit::perMinute(6)->by('verify-email-ip|'.$request->ip()),
            Limit::perHour(12)->by('verify-email|'.$this->emailKey($request)),
        ]);

        RateLimiter::for('resend-verification', fn (Request $request) => [
            Limit::perMinute(3)->by('resend-ip|'.$request->ip()),
            Limit::perHour(6)->by('resend|'.$this->emailKey($request)),
        ]);

        // Sends real mail to an address the caller does not have to own, so
        // the same ceiling as the other mail-sending endpoint.
        RateLimiter::for('forgot-password', fn (Request $request) => [
            Limit::perMinute(3)->by('forgot-ip|'.$request->ip()),
            Limit::perHour(6)->by('forgot|'.$this->emailKey($request)),
        ]);

        // The reset token is 64 random characters, so guessing is not the
        // threat here - this is just a ceiling on a write endpoint.
        RateLimiter::for('reset-password', fn (Request $request) => [
            Limit::perMinute(6)->by('reset-ip|'.$request->ip()),
            Limit::perHour(12)->by('reset|'.$this->emailKey($request)),
        ]);

        // A secure link opens a document without signing in. Its token is 48
        // random characters, so this is a ceiling on PDFs made for strangers
        // rather than a guard against guessing: a reader opens a page or two.
        RateLimiter::for('public-documents', fn (Request $request) => Limit::perMinute(30)->by('public-documents|'.$request->ip()));

        // What a customer sends through a link (Doc 16 Phase G2) - an answer, comments - each a
        // notification to the business: a ceiling per link and address, against flooding it.
        RateLimiter::for('customer-responses', fn (Request $request) => Limit::perHour(20)->by('customer-responses|'.$request->route('token').'|'.$request->ip()));

        // Feedback through a template's own link (Doc 21 Phase I2a), which anyone may open: a ceiling
        // per link and address, above what the customers of one counter's Wi-Fi come to.
        RateLimiter::for('feedback-links', fn (Request $request) => Limit::perHour(60)->by('feedback-links|'.$request->route('code').'|'.$request->ip()));

        // A campaign e-mail's open image and links (Doc 21 Phase D1): mail providers load images through a few
        // addresses of their own, so a wide ceiling per address, and a narrow one per e-mail against flooding it.
        RateLimiter::for('campaign-tracking', fn (Request $request) => [
            Limit::perMinute(600)->by('campaign-tracking|'.$request->ip()),
            Limit::perMinute(30)->by('campaign-tracking-token|'.$request->route('token')),
        ]);
    }

    /**
     * Limiters run before the FormRequest, so the address still arrives in
     * whatever casing the caller used. Folding it here stops "Bob@x.com" and
     * "bob@x.com" from getting a bucket each.
     *
     * A request that sends none - a signed-in user changing their password or
     * their two-factor authentication - counts as its user's, else as its
     * address's: never all in one bucket shared by everybody.
     */
    private function emailKey(Request $request): string
    {
        return strtolower(trim((string) ($request->input('email') ?: $request->user()?->email ?: $request->ip())));
    }
}
