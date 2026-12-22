<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A request for feedback as the list shows it (Doc 21 Phase I1a): who was
 * asked about what, where it stands - and why it was not sent - and whether
 * it may be sent again or cancelled. Never its link.
 */
class FeedbackRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'             => $this->id,
            'contact'        => $this->contact ? ['id' => $this->contact->id, 'name' => $this->contact->name] : null,
            'address'        => $this->address,
            'template'       => $this->template?->name,
            'about'          => $this->about,
            'subject'        => $this->subject_label,
            'status'         => $this->shownStatus(),
            'reason'         => $this->reason,
            'sends'          => $this->sends,
            'asked_at'       => $this->created_at?->toIso8601String(),
            'asked_by'       => $this->creator?->name,
            // Doc 21 Phase I2a: asked by a journey's step.
            'journey'        => $this->enrolment?->journey ? ['id' => $this->enrolment->journey->id, 'name' => $this->enrolment->journey->name] : null,
            'sent_at'        => $this->sent_at?->toIso8601String(),
            'expires_at'     => $this->expires_at?->toIso8601String(),
            'can_send_again' => $this->canSendAgain(),
            'can_cancel'     => $this->canCancel(),
        ];
    }
}
