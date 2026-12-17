<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a new e-mail template starts from (Doc 21 Phase C1b): Marketing's
 * language, if izSuite offers it, and its sender and reply-to address - what
 * a template's own empty fields mean.
 */
class MarketingTemplateOptionsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'language'    => $this->resource['language'],
            'sender_name' => $this->resource['sender_name'],
            'reply_to'    => $this->resource['reply_to'],
        ];
    }
}
