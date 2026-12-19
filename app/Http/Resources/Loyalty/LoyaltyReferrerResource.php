<?php

namespace App\Http\Resources\Loyalty;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Doc 21 Phase H3a: a referrer as their list shows them - their code, who
 * they are, whether they are blocked, the friends they referred that stand
 * and those rewarded - or detailed, as their page does: why and by whom they
 * were blocked, and the code's links at the business's live stores.
 */
class LoyaltyReferrerResource extends JsonResource
{
    public bool $detailed = false;

    public static function detailed(mixed $resource): static
    {
        $resource = new static($resource);
        $resource->detailed = true;

        return $resource;
    }

    public function toArray(Request $request): array
    {
        $list = [
            'id'         => $this->id,
            'code'       => $this->code,
            'customer'   => $this->contact ? ['id' => $this->contact->id, 'name' => $this->contact->name, 'email' => $this->contact->email] : null,
            'blocked'    => $this->blocked_at !== null,
            'referred'   => (int) ($this->referrals_count ?? 0),
            'rewarded'   => (int) ($this->rewarded_count ?? 0),
            'source'     => $this->source,
            'created_at' => $this->created_at?->toIso8601String(),
        ];

        if (! $this->detailed) {
            return $list;
        }

        return [
            ...$list,
            'blocked_at'     => $this->blocked_at?->toIso8601String(),
            'blocked_reason' => $this->blocked_reason,
            'blocked_by'     => $this->blocker?->name,
            'links'          => $this->links,
        ];
    }
}
