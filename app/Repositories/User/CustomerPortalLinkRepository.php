<?php

namespace App\Repositories\User;

use App\Models\User\Contact;
use App\Models\User\CustomerPortalLink;
use App\Models\User\CustomerSubscription;
use App\Models\User\Workspace;

/**
 * Customers' portal links (Doc 20 Phase H1): one working at a time for a
 * customer, until it is revoked - or two, once a merge has brought them
 * another (Doc 20 Phase J4b), until both are revoked together.
 */
class CustomerPortalLinkRepository
{
    /** $contactId's working link, with who sent it last - none: never sent, or revoked. */
    public function liveFor(Workspace $workspace, int $contactId): ?CustomerPortalLink
    {
        return CustomerPortalLink::query()
            ->where('workspace_id', $workspace->id)
            ->where('contact_id', $contactId)
            ->whereNull('revoked_at')
            ->with('sender:id,first_name,last_name')
            ->latest('id')
            ->first();
    }

    /** $subscription's customer: who a link is for, and where it is e-mailed. */
    public function customerOf(CustomerSubscription $subscription): ?Contact
    {
        return Contact::query()->select(['id', 'workspace_id', 'name', 'email'])->find($subscription->contact_id);
    }

    /** The link of $token, with its business and customer. */
    public function findByToken(string $token): ?CustomerPortalLink
    {
        return CustomerPortalLink::query()->with(['workspace', 'contact'])->where('token', $token)->first();
    }

    public function tokenTaken(string $token): bool
    {
        return CustomerPortalLink::query()->where('token', $token)->exists();
    }

    public function create(Workspace $workspace, array $data): CustomerPortalLink
    {
        return CustomerPortalLink::query()->create([...$data, 'workspace_id' => $workspace->id]);
    }

    public function update(CustomerPortalLink $link, array $data): CustomerPortalLink
    {
        $link->update($data);

        return $link->load('sender:id,first_name,last_name');
    }

    /** Revoke every link of $contactId's that works, as $userId: one, or two once a merge brought another (Doc 20 Phase J4b). */
    public function revokeLive(Workspace $workspace, int $contactId, int $userId): void
    {
        CustomerPortalLink::query()
            ->where('workspace_id', $workspace->id)
            ->where('contact_id', $contactId)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'revoked_by' => $userId]);
    }

    public function recordView(CustomerPortalLink $link): void
    {
        $link->increment('views', 1, ['last_viewed_at' => now()]);
    }
}
