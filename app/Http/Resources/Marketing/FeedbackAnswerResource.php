<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

/**
 * Feedback as the list shows it (Doc 21 Phase I1a): whose - no one's, when it
 * was given without a name - about what, its scores and mood, the start of
 * its comment, and whether someone should get back to them.
 */
class FeedbackAnswerResource extends JsonResource
{
    /** The comment's characters a list shows. */
    private const EXCERPT = 140;

    public function toArray(Request $request): array
    {
        return [
            'id'              => $this->id,
            'contact'         => $this->contact ? ['id' => $this->contact->id, 'name' => $this->contact->name] : null,
            'is_anonymous'    => $this->is_anonymous,
            // Phase I2a: who they say they are, through a template's own link, and which.
            'given_name'      => $this->given_name ?? $this->given_contact,
            'link'            => $this->link?->name,
            'source'          => $this->source,
            'template'        => $this->template?->name,
            'about'           => $this->about,
            'subject'         => $this->subject_label,
            'location'        => $this->location?->name,
            'rating'          => $this->rating,
            'csat'            => $this->csat,
            'nps'             => $this->nps,
            'mood'            => $this->mood,
            'comment'         => $this->comment === null ? null : Str::limit($this->comment, self::EXCERPT),
            'answered_on'     => $this->answered_on->toDateString(),
            'wants_follow_up' => $this->wantsFollowUp(),
            'followed_up'     => $this->followed_up_at !== null,
        ];
    }
}
