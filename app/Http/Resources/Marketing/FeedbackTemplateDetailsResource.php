<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** A feedback template in full, for its form (Doc 21 Phase I1a). */
class FeedbackTemplateDetailsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'              => $this->id,
            'name'            => $this->name,
            'subject'         => $this->subject,
            'message'         => $this->message,
            'questions'       => $this->questions,
            'allow_anonymous' => $this->allow_anonymous,
            'purpose_id'      => $this->purpose_id,
            'agreed_only'     => $this->agreed_only,
            'valid_days'      => $this->valid_days,
            'thanks'          => $this->thanks,
            'is_active'       => $this->is_active,
        ];
    }
}
