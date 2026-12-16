<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\Contact;
use App\Models\User\CustomerPortalLink;
use App\Models\User\CustomerSubscription;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\Shared\RowLockRepository;
use App\Repositories\User\CustomerPortalLinkRepository;
use App\Repositories\User\CustomerSubscriptionRepository;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\WorkspaceAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A subscription's customer's portal link (Doc 20 Phase H1, section 20.28),
 * from its page: whether it was sent and opened, e-mailing it - the one that
 * works, or a new one where they have none - and revoking it, so it opens
 * nothing more. One link a customer, whichever of their subscriptions it is
 * sent from - or two, once a merge has brought them another (Doc 20 Phase
 * J4b), which Revoke closes together; a revoked one stays revoked, and
 * sending makes a new one.
 */
class CustomerPortalLinks
{
    use RefusesConflicts;

    public function __construct(
        protected CustomerPortalLinkRepository $links,
        protected CustomerSubscriptionRepository $subscriptions,
        protected CustomerSubscriptionPaymentMail $mail,
        protected RowLockRepository $rowLocks,
        protected WorkspaceAccess $access,
    ) {}

    /**
     * Subscription $id's customer's link as it stands - none: never sent, or
     * revoked.
     *
     * @return array{subscription: CustomerSubscription, contact: ?Contact, link: ?CustomerPortalLink, url: ?string}
     */
    public function state(Workspace $workspace, int $id): array
    {
        $subscription = $this->find($workspace, $id);

        return $this->shown($subscription, $this->links->customerOf($subscription), $this->links->liveFor($workspace, $subscription->contact_id));
    }

    /**
     * Send Portal Link: subscription $id's customer e-mailed their link - one
     * that has begun, to a customer with an e-mail address.
     *
     * @return array{subscription: CustomerSubscription, contact: ?Contact, link: ?CustomerPortalLink, url: ?string}
     */
    public function send(Workspace $workspace, int $id, User $user): array
    {
        $subscription = $this->find($workspace, $id);
        $contact      = $this->links->customerOf($subscription);

        if ($subscription->status === CustomerSubscription::DRAFT) {
            $this->refuse('Activate it first: the portal shows the subscriptions that have begun.');
        }

        if (! filled($contact?->email)) {
            $this->refuse("{$contact?->name} has no e-mail address: add one to their contact first.");
        }

        $link = DB::transaction(function () use ($workspace, $subscription, $contact, $user) {
            // Their contact locked: two sends at once make one link, not two.
            $this->rowLocks->lock($contact);

            $link = $this->links->liveFor($workspace, $subscription->contact_id)
                ?? $this->links->create($workspace, ['contact_id' => $subscription->contact_id, 'token' => $this->token(), 'created_by' => $user->id]);

            return $this->links->update($link, ['last_sent_at' => now(), 'last_sent_by' => $user->id]);
        });

        $this->mail->portal($workspace, $contact->email, $contact->name, $this->url($link));

        ActivityLogService::record('updated', "E-mailed {$contact->name} the link to their customer portal", $subscription, ['source' => 'api']);

        return $this->shown($subscription, $contact, $link);
    }

    /**
     * Revoke Portal Link: subscription $id's customer's link opens nothing
     * more - with any other a merge brought them - and sending again makes a
     * new one.
     *
     * @return array{subscription: CustomerSubscription, contact: ?Contact, link: ?CustomerPortalLink, url: ?string}
     */
    public function revoke(Workspace $workspace, int $id, User $user): array
    {
        $subscription = $this->find($workspace, $id);
        $contact      = $this->links->customerOf($subscription);
        $name         = $contact?->name;

        if ($this->links->liveFor($workspace, $subscription->contact_id) === null) {
            $this->refuse("{$name} has no portal link to revoke.");
        }

        $this->links->revokeLive($workspace, $subscription->contact_id, $user->id);

        ActivityLogService::record('updated', "Revoked {$name}'s customer portal link: it opens nothing more", $subscription, ['source' => 'api']);

        return $this->shown($subscription, $contact, null);
    }

    /**
     * Where the customer opens it: at the API's own address (APP_URL), as a
     * document's secure link is.
     */
    public function url(CustomerPortalLink $link): string
    {
        return rtrim((string) config('app.url'), '/').route('portal.show', $link->token, false);
    }

    private function find(Workspace $workspace, int $id): CustomerSubscription
    {
        return $this->subscriptions->findFor($workspace, $id, $this->access->locations()) ?? abort(404, 'Subscription not found.');
    }

    /** @return array{subscription: CustomerSubscription, contact: ?Contact, link: ?CustomerPortalLink, url: ?string} */
    private function shown(CustomerSubscription $subscription, ?Contact $contact, ?CustomerPortalLink $link): array
    {
        return ['subscription' => $subscription, 'contact' => $contact, 'link' => $link, 'url' => $link ? $this->url($link) : null];
    }

    private function token(): string
    {
        do {
            $token = Str::random(48);
        } while ($this->links->tokenTaken($token));

        return $token;
    }
}
