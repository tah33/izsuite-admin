<?php

namespace App\Http\Resources\Loyalty;

use App\Models\User\LoyaltyMembership;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A loyalty membership (Doc 21 Phase F2a, 21.21) as the members list shows
 * it: its number, status, the day they joined, its points available and
 * pending, its customer and programme. Its page adds its points redeemed
 * and expired, the soonest to expire, why it was suspended or closed and
 * when, the customer's e-mail and phone, the programme's status, who added
 * it, and the membership it was merged into (Phase J5b).
 *
 * @mixin LoyaltyMembership
 */
class LoyaltyMemberResource extends JsonResource
{
    public bool $detailed = false;

    /** The soonest of its points to expire - {points, on} - for its page. */
    public ?array $nextExpiry = null;

    /**
     * The membership as its page shows it.
     *
     * @param  array{membership: LoyaltyMembership, next_expiry: ?array}  $details  as LoyaltyMemberService::details() gives them
     */
    public static function detailed(array $details): static
    {
        $resource = new static($details['membership']);
        $resource->detailed   = true;
        $resource->nextExpiry = $details['next_expiry'];

        return $resource;
    }

    public function toArray(Request $request): array
    {
        return [
            'id'               => $this->id,
            'number'           => $this->number,
            'status'           => $this->status,
            'joined_on'        => $this->joined_on?->toDateString(),
            'available_points' => $this->available_points,
            'pending_points'   => $this->pending_points,
            'tier'             => $this->tier?->name,
            'contact'          => [
                'id'   => $this->contact?->id,
                'name' => $this->contact?->name,
                ...($this->detailed ? ['email' => $this->contact?->email, 'phone' => $this->contact?->phone] : []),
            ],
            'programme'        => [
                'id'          => $this->programme?->id,
                'name'        => $this->programme?->name,
                'points_name' => $this->programme?->points_name,
                ...($this->detailed ? ['status' => $this->programme?->status] : []),
            ],
            ...($this->detailed ? [
                'redeemed_points'  => $this->redeemed_points,
                'expired_points'   => $this->expired_points,
                'next_expiry'      => $this->nextExpiry,
                'tier_id'          => $this->tier_id,
                'tier_since'       => $this->tier_since?->toDateString(),
                'tier_grace_until' => $this->tier_grace_until?->toDateString(),
                'tier_by_hand'     => $this->tier_by_hand,
                'status_reason'    => $this->status_reason,
                'suspended_at'     => $this->suspended_at?->toIso8601String(),
                'closed_at'        => $this->closed_at?->toIso8601String(),
                'merged_into'      => $this->mergedInto ? ['id' => $this->mergedInto->id, 'number' => $this->mergedInto->number] : null,
                'created_at'       => $this->created_at?->toIso8601String(),
                'created_by'       => $this->creator?->name,
            ] : []),
        ];
    }
}
