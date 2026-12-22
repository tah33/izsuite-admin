<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Feedback in full, for its page (Doc 21 Phase I1a): the record it is about,
 * its whole comment, how to reach its customer - unless it has no name - and
 * what was done about it.
 */
class FeedbackAnswerDetailsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'              => $this->id,
            'contact'         => $this->contact ? ['id' => $this->contact->id, 'name' => $this->contact->name, 'email' => $this->contact->email, 'phone' => $this->contact->phone] : null,
            'is_anonymous'    => $this->is_anonymous,
            // Phase I2a: who they say they are and how to reach them, through a template's own link, and which.
            'given'           => $this->given_name || $this->given_contact ? ['name' => $this->given_name, 'contact' => $this->given_contact] : null,
            'link'            => $this->link?->name,
            'source'          => $this->source,
            'template'        => $this->template?->name,
            'about'           => $this->about,
            'subject'         => $this->subject_type ? ['type' => $this->subject_type, 'id' => $this->subject_id, 'label' => $this->subject_label] : null,
            'location'        => $this->location?->name,
            'rating'          => $this->rating,
            'csat'            => $this->csat,
            'nps'             => $this->nps,
            'mood'            => $this->mood,
            'comment'         => $this->comment,
            'may_contact'     => $this->may_contact,
            'answered_on'     => $this->answered_on->toDateString(),
            'wants_follow_up' => $this->wantsFollowUp(),
            'followed_up_at'  => $this->followed_up_at?->toIso8601String(),
            'followed_up_by'  => $this->follower?->name,
            'follow_up_note'  => $this->follow_up_note,
        ];
    }
}
