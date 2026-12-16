<?php

namespace App\Http\Requests\Api\Marketing;

use App\Http\Requests\Api\Crm\SaveCrmOptionRequest;

/**
 * A consent purpose added or changed in Settings → Marketing, Loyalty and
 * Engagement (Doc 21 Phase A1): an entry of CRM's consent purposes list,
 * its name new to that list.
 */
class SaveConsentPurposeRequest extends SaveCrmOptionRequest
{
    protected function prepareForValidation(): void
    {
        if (! $this->route('id')) {
            $this->merge(['kind' => 'consent_purpose']);
        }
    }

    public function rules(): array
    {
        return [...parent::rules(), 'needs_outcome' => ['prohibited']];
    }
}
