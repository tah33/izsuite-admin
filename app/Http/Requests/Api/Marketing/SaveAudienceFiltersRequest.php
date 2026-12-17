<?php

namespace App\Http\Requests\Api\Marketing;

use App\Models\Admin\Language;
use App\Models\User\Contact;
use App\Models\User\CrmOption;
use App\Models\User\CustomerGroup;
use App\Models\User\MarketingConsent;
use App\Models\User\Workspace;
use App\Support\AudienceFilters;
use App\Support\Countries;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A dynamic audience's rules (Doc 21 Phase B2b - see AudienceFilters): each
 * value one of the business's own, or of the lists it is picked from. None
 * at all is every active contact.
 */
class SaveAudienceFiltersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['filters' => ['present', 'array'], ...self::filterRules($this->attributes->get('workspace'), 'filters')];
    }

    public function messages(): array
    {
        return ['filters.present' => 'Choose the rules, or none.', ...self::filterMessages('filters')];
    }

    /** The rules for an audience's filters at $prefix - shared with SaveAudienceRequest, which may add one with them. */
    public static function filterRules(?Workspace $workspace, string $prefix): array
    {
        $max = 'max:'.AudienceFilters::MAX_VALUES;

        return [
            "{$prefix}.contact_types"        => ['sometimes', 'array', 'max:2'],
            "{$prefix}.contact_types.*"      => ['string', Rule::in(Contact::TYPES)],
            "{$prefix}.roles"                => ['sometimes', 'array', 'max:2'],
            "{$prefix}.roles.*"              => ['string', Rule::in(AudienceFilters::ROLES)],
            "{$prefix}.countries"            => ['sometimes', 'array', $max],
            "{$prefix}.countries.*"          => ['string', Rule::in(Countries::codes())],
            "{$prefix}.cities"               => ['sometimes', 'array', 'max:20'],
            // A blank one is left out (see AudienceFilters::normalize()), as is a value twice.
            "{$prefix}.cities.*"             => ['nullable', 'string', 'max:100'],
            "{$prefix}.languages"            => ['sometimes', 'array', 'max:20'],
            "{$prefix}.languages.*"          => ['string', Rule::exists(Language::class, 'code')->where('is_active', true)],
            "{$prefix}.tags"                 => ['sometimes', 'array', 'max:20'],
            "{$prefix}.tags.*"               => ['nullable', 'string', 'max:50'],
            "{$prefix}.tags_match"           => ['sometimes', Rule::in(AudienceFilters::MATCHES)],
            "{$prefix}.customer_group_ids"   => ['sometimes', 'array', $max],
            "{$prefix}.customer_group_ids.*" => ['integer', Rule::exists(CustomerGroup::class, 'id')->where('workspace_id', $workspace?->id)],
            "{$prefix}.lead_source_ids"      => ['sometimes', 'array', $max],
            "{$prefix}.lead_source_ids.*"    => ['integer', Rule::exists(CrmOption::class, 'id')->where('workspace_id', $workspace?->id)->where('kind', 'lead_source')],
            "{$prefix}.consent"              => ['sometimes', 'nullable', 'array'],
            "{$prefix}.consent.channel"      => ["required_with:{$prefix}.consent", Rule::in(MarketingConsent::CHANNELS)],
            "{$prefix}.consent.statuses"     => ["required_with:{$prefix}.consent", 'array', 'max:'.count(AudienceFilters::STATUSES)],
            "{$prefix}.consent.statuses.*"   => ['string', Rule::in(AudienceFilters::STATUSES)],
            "{$prefix}.birthday_months"      => ['sometimes', 'array', 'max:12'],
            "{$prefix}.birthday_months.*"    => ['integer', 'between:1,12'],
        ];
    }

    public static function filterMessages(string $prefix): array
    {
        return [
            "{$prefix}.contact_types.*.in"        => 'Choose individuals or businesses.',
            "{$prefix}.roles.*.in"                => 'Choose customers or suppliers.',
            "{$prefix}.countries.*.in"            => 'Choose a country from the list.',
            "{$prefix}.cities.*.max"              => 'A city can be at most :max characters.',
            "{$prefix}.languages.*.exists"        => 'Choose a language from the list.',
            "{$prefix}.tags.*.max"                => 'A tag can be at most :max characters.',
            "{$prefix}.customer_group_ids.*.exists" => 'Choose one of your customer groups.',
            "{$prefix}.lead_source_ids.*.exists"  => 'Choose one of your lead sources.',
            "{$prefix}.consent.channel.required_with" => 'Choose the channel whose consent counts.',
            "{$prefix}.consent.channel.in"        => 'Choose a channel from the list.',
            "{$prefix}.consent.statuses.required_with" => 'Choose at least one consent status.',
            "{$prefix}.consent.statuses.*.in"     => 'Choose a consent status from the list.',
            "{$prefix}.birthday_months.*.between" => 'Choose a month from the list.',
        ];
    }
}
