<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An e-mail template's preview (Doc 21 Phase C1a): the subject and the whole
 * e-mail's HTML as its contact - or a made-up one - would get it, who it comes
 * from, and the variables left without a value or fallback.
 */
class MarketingTemplatePreviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'subject'     => $this->resource['subject'],
            'html'        => $this->resource['html'],
            'sender_name' => $this->resource['sender_name'],
            'reply_to'    => $this->resource['reply_to'],
            'contact'     => $this->resource['contact'],
            'missing'     => $this->resource['missing'],
        ];
    }
}
