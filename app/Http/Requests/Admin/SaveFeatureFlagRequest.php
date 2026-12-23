<?php

namespace App\Http\Requests\Admin;

use App\Models\Admin\FeatureFlag;
use App\Support\Countries;
use App\Support\FeatureCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A feature flag (Doc 15 section 15.12 - Phase E1): its key - one of the
 * features the app asks about, which has no flag yet - name, description,
 * switch, audience (businesses by ID, countries, plans, the share of them),
 * days and the admin responsible.
 */
class SaveFeatureFlagRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $editing = $this->route('id') !== null;

        return [
            'key'            => $editing ? ['prohibited'] : ['required', 'string', Rule::in(FeatureCatalog::keys()), Rule::unique('feature_flags', 'key')],
            'name'           => ['required', 'string', 'max:100'],
            'description'    => ['nullable', 'string', 'max:2000'],
            'status'         => ['required', Rule::in([FeatureFlag::ON, FeatureFlag::OFF])],
            'businesses'     => ['nullable', 'string', 'max:5000'],
            'countries'      => ['nullable', 'array'],
            'countries.*'    => [Rule::in(Countries::codes())],
            'packages'       => ['nullable', 'array'],
            'packages.*'     => [Rule::exists('packages', 'key')],
            'percentage'     => ['required', 'integer', 'min:0', 'max:100'],
            'starts_at'      => ['nullable', 'date'],
            'ends_at'        => ['nullable', 'date', 'after:starts_at'],
            'responsible_id' => ['nullable', 'integer'],
        ];
    }

    public function messages(): array
    {
        return [
            'key.required'    => 'Choose the feature from the list.',
            'key.in'          => 'The app asks about no such feature: a flag for it would do nothing.',
            'key.unique'      => 'This feature has a flag already: change that one.',
            'key.prohibited'  => 'A flag keeps the feature it was made for.',
            'ends_at.after'   => 'The end comes after the start.',
        ];
    }
}
