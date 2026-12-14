<?php

namespace App\Http\Resources\Subscriptions;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A subscription's customer's portal link (Doc 20 Phase H1): where it is
 * sent, whether it may be - once the subscription has begun - and the link
 * that works: its address, when and by whom it was e-mailed last, and how
 * often and when it was opened. Wraps CustomerPortalLinks' state.
 */
class CustomerPortalLinkResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $subscription = $this->resource['subscription'];
        $link         = $this->resource['link'];
        $sender       = $link?->sender;

        return [
            'email'    => $this->resource['contact']?->email,
            'sendable' => $subscription->status !== $subscription::DRAFT,
            'link'     => $link ? [
                'url'            => $this->resource['url'],
                'sent_at'        => $link->last_sent_at?->toIso8601String(),
                'sent_by'        => $sender ? trim("{$sender->first_name} {$sender->last_name}") : null,
                'views'          => $link->views,
                'last_viewed_at' => $link->last_viewed_at?->toIso8601String(),
            ] : null,
        ];
    }
}
