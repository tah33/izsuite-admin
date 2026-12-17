<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Settings → Marketing, Loyalty and Engagement (Doc 21 Phase A1): what is
 * saved - empty where the business's own is used - and the business's own.
 *
 * @property array $resource
 */
class MarketingSettingsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $settings = $this->resource['settings'];

        return [
            'sender_name'      => $settings->sender_name,
            'reply_to'         => $settings->reply_to,
            'default_language' => $settings->default_language,
            // Phase A2c: whether consent given online waits for the customer to confirm it by e-mail.
            'confirm_opt_in'   => (bool) $settings->confirm_opt_in,
            // Phase C2a: whether campaigns wait for someone who may approve them.
            'campaign_approval' => (bool) $settings->campaign_approval,
            'defaults'         => $this->resource['defaults'],
        ];
    }
}
