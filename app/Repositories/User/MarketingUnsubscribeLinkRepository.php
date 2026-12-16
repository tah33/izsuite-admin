<?php

namespace App\Repositories\User;

use App\Models\User\MarketingUnsubscribeLink;

/** The unsubscribe links' queries (Doc 21 Phase A2b). */
class MarketingUnsubscribeLinkRepository
{
    public function create(array $data): MarketingUnsubscribeLink
    {
        return MarketingUnsubscribeLink::query()->create($data);
    }

    /** The link whose token is $token, with its business; none for a token never made. */
    public function findByToken(string $token): ?MarketingUnsubscribeLink
    {
        return MarketingUnsubscribeLink::query()->with('workspace')->where('token_hash', hash('sha256', $token))->first();
    }

    /**
     * $link read again, its row locked until the transaction ends: one
     * unsubscribe at a time through it - its button clicked twice, or a mail
     * program's one-click with it - the second finding the first's done.
     */
    public function locked(MarketingUnsubscribeLink $link): MarketingUnsubscribeLink
    {
        return MarketingUnsubscribeLink::query()->whereKey($link->id)->lockForUpdate()->firstOrFail()->setRelation('workspace', $link->workspace);
    }

    /** $link followed: the first time it was is kept. */
    public function markUsed(MarketingUnsubscribeLink $link): void
    {
        if ($link->used_at === null) {
            $link->update(['used_at' => now()]);
        }
    }
}
