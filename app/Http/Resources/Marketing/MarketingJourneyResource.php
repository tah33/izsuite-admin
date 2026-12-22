<?php

namespace App\Http\Resources\Marketing;

use App\Models\User\MarketingJourneyStep;
use App\Models\User\User;
use DateTimeInterface;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Doc 21 Phase E1: a journey, as the list shows it - and, detailed, as its
 * page does: its trigger, its steps in order with what each e-mail did, and
 * how many went in, are in it, finished it and left it.
 */
class MarketingJourneyResource extends JsonResource
{
    public bool $detailed = false;

    /** The journey as its page shows it. */
    public static function detailed(mixed $resource): static
    {
        $resource = new static($resource);
        $resource->detailed = true;

        return $resource;
    }

    public function toArray(Request $request): array
    {
        $list = [
            'id'          => $this->id,
            'name'        => $this->name,
            'status'      => $this->status,
            'trigger'     => $this->trigger,
            'location'    => $this->location?->name,
            'in_progress' => (int) $this->in_progress_count,
            'entered'     => (int) $this->in_progress_count + (int) $this->completed_count + (int) $this->exited_count,
            'updated_at'  => $this->updated_at?->toIso8601String(),
            'updated_by'  => $this->updater?->name,
        ];

        if (! $this->detailed) {
            return $list;
        }

        $counts = $this->relationLoaded('emailCounts') ? $this->getRelation('emailCounts') : [];
        // Doc 21 Phase I2a: by feedback template, how many of its requests went and were answered.
        $asked = $this->relationLoaded('feedbackCounts') ? $this->getRelation('feedbackCounts') : [];

        return [
            ...$list,
            'location_id'     => $this->location_id,
            'trigger_days'    => $this->trigger_days,
            // Phase E3a: another app's trigger, that app off - no one enters it, those in it waiting.
            'trigger_app_off' => $this->relationLoaded('triggerAppOff') && $this->getRelation('triggerAppOff'),
            'allow_reentry'   => (bool) $this->allow_reentry,
            'exit_condition'  => $this->exit_condition,
            'notes'           => $this->notes,
            'completed'       => (int) $this->completed_count,
            'exited'          => (int) $this->exited_count,
            'checked_until'   => $this->checked_until?->toIso8601String(),
            'ended_at'        => $this->ended_at?->toIso8601String(),
            'steps'           => $this->steps->map(fn (MarketingJourneyStep $step) => [
                'id'                 => $step->id,
                'position'           => $step->position,
                'kind'               => $step->kind,
                'template_id'        => $step->template_id,
                'template'           => $step->template?->name,
                'template_status'    => $step->template?->status,
                'consent_purpose_id' => $step->consent_purpose_id,
                'purpose'            => $step->purpose?->name,
                'purpose_active'     => $step->purpose ? (bool) $step->purpose->is_active : null,
                'wait_amount'        => $step->wait_amount,
                'wait_unit'          => $step->wait_unit,
                'condition'          => $step->condition,
                'customer_group_id'  => $step->customer_group_id,
                'customer_group'     => $step->customerGroup?->name,
                'tag'                => $step->tag,
                'offer'              => $step->offer,
                'coupon_id'          => $step->coupon_id,
                'coupon'             => $step->coupon ? ['name' => $step->coupon->name, 'code' => $step->coupon->code, 'status' => $step->coupon->status] : null,
                'valid_days'         => $step->valid_days,
                'programme_id'       => $step->programme_id,
                'programme'          => $step->programme ? ['name' => $step->programme->name, 'points_name' => $step->programme->points_name, 'status' => $step->programme->status] : null,
                'points'             => $step->points,
                'emails'             => $step->campaign_id ? ($counts[$step->campaign_id] ?? null) : null,
                'feedback_template_id' => $step->feedback_template_id,
                'feedback_template'    => $step->feedbackTemplate ? ['name' => $step->feedbackTemplate->name, 'is_active' => $step->feedbackTemplate->is_active] : null,
                'feedback'             => $asked[$step->feedback_template_id] ?? null,
            ])->values(),
            'created'         => $this->act($this->creator, $this->created_at),
        ];
    }

    /** Who did something, and when: none when it was not done. */
    private function act(?User $user, ?DateTimeInterface $at): ?array
    {
        return $at ? ['by' => $user?->name, 'at' => $at->format(DATE_ATOM)] : null;
    }
}
