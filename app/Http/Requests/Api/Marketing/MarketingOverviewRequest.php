<?php

namespace App\Http\Requests\Api\Marketing;

use App\Http\Requests\Api\Loyalty\LoyaltyOverviewRequest;
use App\Models\User\MarketingConsent;
use Illuminate\Validation\Rule;

class MarketingOverviewRequest extends LoyaltyOverviewRequest
{
    /**
     * Marketing's Overview (Doc 21 section 21.4 - Phase I3a): as Loyalty's -
     * its period, a location, a customer group and a programme - and, for its
     * campaigns, one of them or a journey, a channel, the audience they went
     * to and the currency of the sales they brought.
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'campaign_id' => ['nullable', 'integer'],
            'journey_id'  => ['nullable', 'integer'],
            'audience_id' => ['nullable', 'integer'],
            'channel'     => ['nullable', Rule::in(MarketingConsent::CHANNELS)],
            'currency'    => ['nullable', Rule::in($this->attributes->get('workspace')?->currencyCodes() ?? [])],
        ];
    }
}
