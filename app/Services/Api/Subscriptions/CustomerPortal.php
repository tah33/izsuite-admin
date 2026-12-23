<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\CustomerPortalLink;
use App\Repositories\User\CustomerPortalLinkRepository;
use App\Repositories\User\CustomerSubscriptionPeriodRepository;
use App\Repositories\User\CustomerSubscriptionRepository;
use App\Services\Documents\DocumentLinks;
use App\Services\Documents\DocumentPdf;
use App\Services\Shared\Features;
use App\Services\User\Apps\WorkspaceApps;
use App\Support\FeatureCatalog;

/**
 * What a customer's portal link opens (Doc 20 Phase H1, section 20.28) -
 * /portal/{token} - without signing in: their page, each opening counted,
 * and from it each of their invoices at its own secure link, made where it
 * has none. A link revoked, its customer gone, or the business's
 * Subscriptions app switched off opens nothing. (Phase H3) Each of their
 * subscriptions' confirmations, as a PDF.
 */
class CustomerPortal
{
    public function __construct(
        protected CustomerPortalLinkRepository $links,
        protected CustomerSubscriptionRepository $subscriptions,
        protected CustomerSubscriptionPeriodRepository $periods,
        protected CustomerPortalScreen $screen,
        protected DocumentLinks $documentLinks,
        protected DocumentPdf $documentPdf,
    ) {}

    /** The page of $token's customer - none: the link no longer works. */
    public function page(string $token): ?string
    {
        $link = $this->link($token);

        if (! $link) {
            return null;
        }

        $this->links->recordView($link);

        return view('portal.show', $this->screen->of($link, $this->subscriptions->ofCustomer($link->workspace, $link->contact_id)))->render();
    }

    /** Where invoice $id of $token's customer opens: its own secure link - none: the link no longer works, or it is not an issued invoice of theirs. */
    public function invoice(string $token, int $id): ?string
    {
        $link    = $this->link($token);
        $ids     = $link ? $this->subscriptions->idsOfCustomer($link->workspace, $link->contact_id) : [];
        $invoice = $ids ? $this->periods->invoiceOf($ids, $id) : null;

        // Made by none, as one an e-mail sent automatically makes.
        return $invoice ? $this->documentLinks->url($this->documentLinks->ensure($link->workspace, $invoice, null)) : null;
    }

    /** @return ?array{0: string, 1: string} Phase H3: subscription $id of $token's customer's confirmation - its file name and PDF - none: the link no longer works, or it is not one of theirs that has begun. */
    public function subscription(string $token, int $id): ?array
    {
        $link         = $this->link($token);
        $subscription = $link ? $this->subscriptions->findOfCustomer($link->workspace, $link->contact_id, $id) : null;

        return $subscription ? $this->documentPdf->subscription($link->workspace, $this->subscriptions->loadForDocument($subscription)) : null;
    }

    /** The link of $token while it works - none: revoked, its customer gone, or the Subscriptions app, or its portal, off. */
    public function link(string $token): ?CustomerPortalLink
    {
        $link = $this->links->findByToken($token);

        return $link && ! $link->revoked_at && $link->contact && WorkspaceApps::for($link->workspace)->has('subscriptions')
            && Features::enabled(FeatureCatalog::CUSTOMER_PORTAL, $link->workspace) ? $link : null;
    }
}
