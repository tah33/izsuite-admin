<?php

namespace App\Http\Resources\Marketing;

use App\Models\User\MarketingCampaign;
use App\Models\User\User;
use DateTimeInterface;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A campaign (Doc 21 Phase C2a): as the list shows it - its name, status,
 * scope, audience, when it goes out and who changed it last, when - or,
 * detailed, as its page does: what it uses, whom it comes from, its
 * objective, tags and notes, and who asked for its approval, approved it,
 * sent it back, scheduled or cancelled it.
 */
class MarketingCampaignResource extends JsonResource
{
    public bool $detailed = false;

    /** The campaign as its page shows it. */
    public static function detailed(mixed $resource): static
    {
        $resource = new static($resource);
        $resource->detailed = true;

        return $resource;
    }

    public function toArray(Request $request): array
    {
        $list = [
            'id'            => $this->id,
            'name'          => $this->name,
            'status'        => $this->status,
            'location'      => $this->location?->name,
            'audience'      => $this->audience?->name,
            'scheduled_for' => $this->scheduled_for?->toIso8601String(),
            'updated_at'    => $this->updated_at?->toIso8601String(),
            'updated_by'    => $this->updater?->name,
            // Doc 21 Phase E3c: how often a recurring one goes out - its next time is scheduled_for.
            'repeat'        => $this->repeat_unit ? ['every' => $this->repeat_every, 'unit' => $this->repeat_unit] : null,
        ];

        if (! $this->detailed) {
            return $list;
        }

        return [
            ...$list,
            'channel'            => $this->channel,
            'location_id'        => $this->location_id,
            'audience_id'        => $this->audience_id,
            'consent_purpose_id' => $this->consent_purpose_id,
            'purpose'            => $this->purpose?->name,
            'purpose_active'     => $this->purpose ? (bool) $this->purpose->is_active : null,
            'template_id'        => $this->template_id,
            'template'           => $this->template?->name,
            'template_status'    => $this->template?->status,
            'sender_name'        => $this->sender['name'] ?? null,
            'reply_to'           => $this->sender['reply_to'] ?? null,
            'objective'          => $this->objective,
            'tags'               => $this->tags ?? [],
            'notes'              => $this->notes,
            'send_method'        => $this->send_method,
            // Phase E3c: a recurring one's repeat, from its first time; how many campaigns it made; or the one that made it.
            'repeat'             => $this->repeat_unit ? [
                'every' => $this->repeat_every,
                'unit'  => $this->repeat_unit,
                'from'  => $this->repeat_from?->toIso8601String(),
                'until' => $this->repeat_until?->toDateString(),
                'times' => $this->repeat_times,
            ] : null,
            'made'               => (int) $this->repeat_made,
            'recurring'          => $this->recurring_id ? ['id' => $this->recurring_id, 'name' => $this->recurring?->name, 'occurrence' => $this->occurrence] : null,
            'scheduled_by'       => $this->scheduler?->name,
            'requested'          => $this->act($this->requester, $this->requested_at),
            'approved'           => $this->act($this->approver, $this->approved_at),
            'returned'           => $this->returned_at ? [...$this->act($this->returner, $this->returned_at), 'reason' => $this->return_reason] : null,
            'cancelled'          => $this->act($this->canceller, $this->cancelled_at),
            'started'            => $this->act($this->sentBy, $this->started_at),
            'paused'             => $this->act($this->pauser, $this->paused_at),
            'finished_at'        => $this->finished_at?->toIso8601String(),
            'failure_reason'     => $this->failure_reason,
            // Phase C4a: going out, what it waits for - quiet_hours, daily_limit or retry - and until when.
            'waiting'            => $this->status === MarketingCampaign::SENDING && $this->waiting_until ? ['for' => $this->waiting_for, 'until' => $this->waiting_until->toIso8601String()] : null,
            'messages'           => $this->relationLoaded('messageCounts') ? $this->getRelation('messageCounts') : null,
            'created'            => $this->act($this->creator, $this->created_at),
        ];
    }

    /** Who did something, and when: none when it was not done. */
    private function act(?User $user, ?DateTimeInterface $at): ?array
    {
        return $at ? ['by' => $user?->name, 'at' => $at->format(DATE_ATOM)] : null;
    }
}
