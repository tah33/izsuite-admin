<?php

namespace App\Http\Requests\Api\Marketing;

use App\Models\Admin\Language;
use App\Models\User\AudienceField;
use App\Models\User\Contact;
use App\Models\User\CrmOption;
use App\Models\User\CustomerGroup;
use App\Models\User\CustomerPlan;
use App\Models\User\Item;
use App\Models\User\ItemBrand;
use App\Models\User\ItemCategory;
use App\Models\User\MarketingConsent;
use App\Models\User\Workspace;
use App\Services\Api\Marketing\AudienceFieldRuleService;
use App\Support\AudienceFilters;
use App\Support\Countries;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * A dynamic audience's rules (Doc 21 Phases B2b, B3a and B3c - see
 * AudienceFilters): each value one of the business's own, or of the lists it
 * is picked from; at most no fewer than at least. None at all is every
 * active contact.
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

    public function after(): array
    {
        return [fn (Validator $validator) => self::checkRanges($validator, 'filters')];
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
            // Phase B3a: purchases in the period, the last purchase, subscriptions.
            "{$prefix}.purchase_days"           => ['sometimes', 'nullable', 'integer', 'between:1,'.AudienceFilters::MAX_DAYS],
            "{$prefix}.purchases_min"           => ['sometimes', 'nullable', 'integer', 'between:0,100000'],
            "{$prefix}.purchases_max"           => ['sometimes', 'nullable', 'integer', 'between:0,100000'],
            "{$prefix}.spent_min"               => ['sometimes', 'nullable', 'numeric', 'between:0,999999999999'],
            "{$prefix}.spent_max"               => ['sometimes', 'nullable', 'numeric', 'between:0,999999999999'],
            "{$prefix}.bought_item_ids"         => ['sometimes', 'array', $max],
            "{$prefix}.bought_item_ids.*"       => ['integer', Rule::exists(Item::class, 'id')->where('workspace_id', $workspace?->id)],
            "{$prefix}.bought_category_ids"     => ['sometimes', 'array', $max],
            "{$prefix}.bought_category_ids.*"   => ['integer', Rule::exists(ItemCategory::class, 'id')->where('workspace_id', $workspace?->id)],
            "{$prefix}.bought_brand_ids"        => ['sometimes', 'array', $max],
            "{$prefix}.bought_brand_ids.*"      => ['integer', Rule::exists(ItemBrand::class, 'id')->where('workspace_id', $workspace?->id)],
            "{$prefix}.bought_through"          => ['sometimes', 'array', 'max:'.count(AudienceFilters::SOURCES)],
            "{$prefix}.bought_through.*"        => ['string', Rule::in(AudienceFilters::SOURCES)],
            "{$prefix}.last_purchase"           => ['sometimes', 'nullable', Rule::in(AudienceFilters::LAST_PURCHASE)],
            "{$prefix}.last_purchase_days"      => ["required_if:{$prefix}.last_purchase,within,over", 'nullable', 'integer', 'between:1,'.AudienceFilters::MAX_DAYS],
            "{$prefix}.subscription_plan_ids"   => ['sometimes', 'array', $max],
            "{$prefix}.subscription_plan_ids.*" => ['integer', Rule::exists(CustomerPlan::class, 'id')->where('workspace_id', $workspace?->id)],
            "{$prefix}.subscription_statuses"   => ['sometimes', 'array', 'max:'.count(AudienceFilters::SUBSCRIPTION_STATUSES)],
            "{$prefix}.subscription_statuses.*" => ['string', Rule::in(AudienceFilters::SUBSCRIPTION_STATUSES)],
            // Phase B3c: conditions on the Audience fields, each one's own - checked as its type by AudienceFieldRuleService.
            "{$prefix}.audience_fields"            => ['sometimes', 'array', 'max:'.AudienceFieldRuleService::MAX],
            "{$prefix}.audience_fields.*"          => ['array'],
            "{$prefix}.audience_fields.*.field_id" => ['required', 'integer', 'distinct', Rule::exists(AudienceField::class, 'id')->where('workspace_id', $workspace?->id)],
            "{$prefix}.audience_fields.*.values"   => ['sometimes', 'nullable', 'array', 'max:'.AudienceFilters::MAX_VALUES],
            "{$prefix}.audience_fields.*.values.*" => ['nullable', 'string', 'max:255'],
            "{$prefix}.audience_fields.*.value"    => ['sometimes', 'nullable'],
            "{$prefix}.audience_fields.*.min"      => ['sometimes', 'nullable'],
            "{$prefix}.audience_fields.*.max"      => ['sometimes', 'nullable'],
            "{$prefix}.audience_fields.*.from"     => ['sometimes', 'nullable'],
            "{$prefix}.audience_fields.*.to"       => ['sometimes', 'nullable'],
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
            ...self::activityMessages($prefix),
            ...self::fieldMessages($prefix),
        ];
    }

    /** Phase B3a's rules' messages. */
    private static function activityMessages(string $prefix): array
    {
        $days      = 'Give the days as a whole number from 1 to '.AudienceFilters::MAX_DAYS.'.';
        $purchases = 'Give a whole number of purchases, from 0 to 100000.';
        $amount    = 'Give an amount of 0 or more.';

        return [
            "{$prefix}.purchase_days.integer"           => $days,
            "{$prefix}.purchase_days.between"           => $days,
            "{$prefix}.purchases_min.integer"           => $purchases,
            "{$prefix}.purchases_min.between"           => $purchases,
            "{$prefix}.purchases_max.integer"           => $purchases,
            "{$prefix}.purchases_max.between"           => $purchases,
            "{$prefix}.spent_min.numeric"               => $amount,
            "{$prefix}.spent_min.between"               => $amount,
            "{$prefix}.spent_max.numeric"               => $amount,
            "{$prefix}.spent_max.between"               => $amount,
            "{$prefix}.bought_item_ids.*.exists"       => 'Choose one of your items.',
            "{$prefix}.bought_category_ids.*.exists"   => 'Choose one of your item categories.',
            "{$prefix}.bought_brand_ids.*.exists"      => 'Choose one of your brands.',
            "{$prefix}.bought_through.*.in"            => 'Choose where they bought from the list.',
            "{$prefix}.last_purchase.in"               => 'Choose when they last bought from the list.',
            "{$prefix}.last_purchase_days.required_if" => 'Give the number of days.',
            "{$prefix}.last_purchase_days.integer"     => $days,
            "{$prefix}.last_purchase_days.between"     => $days,
            "{$prefix}.subscription_plan_ids.*.exists" => 'Choose one of your subscription plans.',
            "{$prefix}.subscription_statuses.*.in"     => 'Choose a subscription status from the list.',
        ];
    }

    /** Phase B3c's rules' messages: the rest are AudienceFieldRuleService's. */
    private static function fieldMessages(string $prefix): array
    {
        return [
            "{$prefix}.audience_fields.max"                 => 'Use up to '.AudienceFieldRuleService::MAX.' audience fields.',
            "{$prefix}.audience_fields.*.array"             => 'Choose the audience field and its values.',
            "{$prefix}.audience_fields.*.field_id.required" => 'Choose the audience field.',
            "{$prefix}.audience_fields.*.field_id.exists"   => 'Choose one of your audience fields.',
            "{$prefix}.audience_fields.*.field_id.distinct" => 'Use each audience field once.',
            "{$prefix}.audience_fields.*.values.max"        => 'Choose up to :max values.',
            "{$prefix}.audience_fields.*.values.*.max"      => 'A value can be at most :max characters.',
        ];
    }

    /** Phase B3a: the rules at $prefix with at most below at least refused, on the most. */
    public static function checkRanges(Validator $validator, string $prefix): void
    {
        $filters = data_get($validator->getData(), $prefix);

        foreach (['purchases', 'spent'] as $range) {
            [$least, $most] = [$filters["{$range}_min"] ?? null, $filters["{$range}_max"] ?? null];

            if (is_numeric($least) && is_numeric($most) && (float) $most < (float) $least && ! $validator->errors()->has("{$prefix}.{$range}_max")) {
                $validator->errors()->add("{$prefix}.{$range}_max", 'At most can\'t be below at least.');
            }
        }
    }
}
