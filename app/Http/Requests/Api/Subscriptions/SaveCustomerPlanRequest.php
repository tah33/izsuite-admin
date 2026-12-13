<?php

namespace App\Http\Requests\Api\Subscriptions;

use App\Models\User\Contact;
use App\Models\User\CustomerPlan;
use App\Models\User\CustomerPlanLine;
use App\Models\User\CustomerUsageMetric;
use App\Models\User\Item;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A subscription plan made or changed (Doc 20 sections 20.5 to 20.8 - Phases
 * A1 and A2): its code and name, public description, currency, billing
 * interval - so many days, weeks, months or years - and timing, payment terms
 * in days (none: the customer's or the business's), notes and terms, its
 * lines - at least one item the business sells - and its add-ons.
 *
 * Each line or add-on has its billing model: a fixed price for its quantity,
 * a price per unit of the subscription's quantity, graduated or volume tiers
 * (2 to 10, each up to a quantity, the last for everything above), or
 * metered by one of the business's usage metrics, with the usage a period
 * includes; an add-on may be one-time. Each says whether a subscription's
 * discount applies to it. A new plan is a draft, or active at once; a plan's
 * status is changed apart. Tiers are checked in order by CustomerPlanService.
 *
 * Phase D1: a line may be one-time too (20.16), each one-time line or add-on
 * of its kind; and its trial (20.15) - its days (0: none), whether it is
 * converted as it ends, and when its one-time charges are invoiced.
 */
class SaveCustomerPlanRequest extends FormRequest
{
    private const QUANTITY = 'max:999999999.999';

    private const MONEY = 'max:9999999999999.99';

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $workspace = $this->attributes->get('workspace');

        return [
            'code'           => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]*$/'],
            'name'           => ['required', 'string', 'max:100'],
            'description'    => ['nullable', 'string', 'max:2000'],
            'status'         => ['sometimes', Rule::in([CustomerPlan::DRAFT, CustomerPlan::ACTIVE])],
            'currency'       => ['required', 'string', Rule::in($workspace?->currencyCodes() ?? [])],
            'interval_unit'  => ['required', Rule::in(array_keys(CustomerPlan::UNITS))],
            'interval_count' => ['required', 'integer', 'min:1', 'max:'.(CustomerPlan::UNITS[$this->input('interval_unit')] ?? 366)],
            'timing'         => ['required', Rule::in(CustomerPlan::TIMINGS)],
            'payment_terms'  => ['nullable', 'integer', 'min:0', 'max:'.Contact::MAX_PAYMENT_TERMS],
            'notes'          => ['nullable', 'string', 'max:5000'],
            // Phase D1: its trial. None sent: as a new plan has it - no trial.
            'trial_days'         => ['sometimes', 'integer', 'min:0', 'max:'.CustomerPlan::MAX_TRIAL_DAYS],
            'trial_auto_convert' => ['sometimes', 'boolean'],
            'trial_charges'      => ['sometimes', Rule::in(CustomerPlan::TRIAL_CHARGES)],
            // Phase D2a: none sent, a new plan takes the settings', a plan changed keeps its own.
            'proration'          => ['sometimes', Rule::in(CustomerPlan::PRORATIONS)],
            // Phase E4b: its term in billing periods - none, it runs until it is cancelled - and its renewal.
            'term_periods'       => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.CustomerPlan::MAX_TERM_PERIODS],
            'renewal'            => ['sometimes', Rule::in(CustomerPlan::RENEWALS)],
            'renewal_price'      => ['sometimes', Rule::in(CustomerPlan::RENEWAL_PRICES)],
            'lines'          => ['required', 'array', 'min:1', 'max:50'],
            ...$this->lineRules('lines', CustomerPlanLine::ADDON_MODELS),
            // None sent: none.
            'addons'         => ['nullable', 'array', 'max:20'],
            ...$this->lineRules('addons', CustomerPlanLine::ADDON_MODELS),
        ];
    }

    /** The rules of each of $key's lines, billed by one of $models. */
    private function lineRules(string $key, array $models): array
    {
        $workspace = $this->attributes->get('workspace');
        $model     = "{$key}.*.billing_model";
        $tiered    = $model.','.implode(',', CustomerPlanLine::TIERED);

        return [
            // A line it has, kept where it is.
            "{$key}.*.id"                => ['nullable', 'integer'],
            "{$key}.*.item_id"           => ['required', 'integer', Rule::exists(Item::class, 'id')->where('workspace_id', $workspace?->id)->whereIn('usage', [Item::USAGE_SALES, Item::USAGE_BOTH])],
            "{$key}.*.description"       => ['nullable', 'string', 'max:500'],
            "{$key}.*.billing_model"     => ['required', Rule::in($models)],
            // Phase D1: what a one-time charge is - a setup fee… (none: Other)
            "{$key}.*.charge_kind"       => ["exclude_unless:{$model},".CustomerPlan::ONE_TIME, 'nullable', Rule::in(array_keys(CustomerPlanLine::CHARGE_KINDS))],
            // Metered: what it meters and the usage each period includes, its quantity none of its own.
            "{$key}.*.usage_metric_id"   => ["exclude_unless:{$model},".CustomerPlan::METERED, 'required', 'integer', Rule::exists(CustomerUsageMetric::class, 'id')->where('workspace_id', $workspace?->id)],
            "{$key}.*.included_quantity" => ["exclude_unless:{$model},".CustomerPlan::METERED, 'nullable', 'numeric', 'decimal:0,3', 'min:0', self::QUANTITY],
            "{$key}.*.quantity"          => ["exclude_if:{$model},".CustomerPlan::METERED, 'required', 'numeric', 'decimal:0,3', 'gt:0', self::QUANTITY],
            // Kept as it is, or the item's, without Manage Pricing (CustomerPlanService); a tiered line's are its tiers'.
            "{$key}.*.unit_price"        => ['nullable', 'numeric', 'decimal:0,2', 'min:0', self::MONEY],
            "{$key}.*.tiers"             => ["exclude_unless:{$tiered}", 'required', 'array', 'min:2', 'max:'.CustomerPlanLine::MAX_TIERS],
            "{$key}.*.tiers.*.up_to"     => ['nullable', 'numeric', 'decimal:0,3', 'gt:0', self::QUANTITY],
            "{$key}.*.tiers.*.unit_price" => ['nullable', 'numeric', 'decimal:0,2', 'min:0', self::MONEY],
            "{$key}.*.tiers.*.flat_fee"  => ['nullable', 'numeric', 'decimal:0,2', 'min:0', self::MONEY],
            "{$key}.*.discountable"      => ['sometimes', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        $attributes = ['interval_count' => 'interval', 'interval_unit' => 'interval', 'term_periods' => 'term'];

        foreach (['lines', 'addons'] as $key) {
            $attributes += [
                "{$key}.*.item_id"            => 'item',
                "{$key}.*.description"        => 'description',
                "{$key}.*.billing_model"      => 'billing model',
                "{$key}.*.charge_kind"        => 'kind of charge',
                "{$key}.*.usage_metric_id"    => 'usage metric',
                "{$key}.*.included_quantity"  => 'included usage',
                "{$key}.*.quantity"           => 'quantity',
                "{$key}.*.unit_price"         => 'price',
                "{$key}.*.tiers"              => 'tiers',
                "{$key}.*.tiers.*.up_to"      => 'up to',
                "{$key}.*.tiers.*.unit_price" => 'price',
                "{$key}.*.tiers.*.flat_fee"   => 'flat fee',
            ];
        }

        return $attributes;
    }

    public function messages(): array
    {
        $messages = [
            'code.regex'     => 'Use letters, digits, dashes, dots and underscores.',
            'lines.required' => 'Add at least one product or service.',
            'lines.min'      => 'Add at least one product or service.',
            'addons.max'     => 'A plan has up to 20 add-ons.',
            'trial_days.max' => 'A trial is '.CustomerPlan::MAX_TRIAL_DAYS.' days at most.',
            'term_periods.min' => 'A term is one billing period at least - or leave it empty for none.',
            'term_periods.max' => 'A term is '.CustomerPlan::MAX_TERM_PERIODS.' billing periods at most.',
        ];

        foreach (['lines', 'addons'] as $key) {
            $messages += [
                "{$key}.*.item_id.exists"          => 'Choose an item the business sells.',
                "{$key}.*.usage_metric_id.required" => 'Choose what it meters.',
                "{$key}.*.usage_metric_id.exists"  => 'Choose one of your usage metrics.',
                "{$key}.*.tiers.required"          => 'Give it its tiers.',
                "{$key}.*.tiers.min"               => 'Give it at least two tiers: one price for every unit is Per unit.',
                "{$key}.*.tiers.max"               => 'A line has up to '.CustomerPlanLine::MAX_TIERS.' tiers.',
            ];
        }

        return $messages;
    }
}
