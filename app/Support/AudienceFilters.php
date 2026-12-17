<?php

namespace App\Support;

use App\Models\User\CustomerSubscription;

/**
 * A dynamic audience's rules (Doc 21 section 21.8 - Phase B2b), as kept in
 * audiences.filters. Each is optional; a contact matches when it meets every
 * rule set, and a rule when it has any of its values - its tags any or all:
 *
 *  - contact_types: individual, business;
 *  - roles: customer (a customer, or both), supplier (a supplier, or both);
 *  - countries and cities: the billing address's - cities whatever their case;
 *  - languages: the preferred language;
 *  - tags, whatever their case, with tags_match: any or all;
 *  - customer_group_ids: in any of these groups;
 *  - lead_source_ids: converted from a CRM lead with one of these sources;
 *  - consent: a channel and the statuses on it, as the Overview counts them;
 *  - birthday_months: 1 to 12.
 *
 * Phase B3a's, on what they did - a purchase an issued invoice, whatever app
 * made it, less the credit notes issued (see AudienceActivityRepository):
 *
 *  - purchase_days: the period the next five count - the last N days, else
 *    ever;
 *  - purchases_min, purchases_max: how many purchases - a deposit not one;
 *  - spent_min, spent_max: what they spent, in the base currency;
 *  - bought_item_ids, bought_category_ids, bought_brand_ids: bought one;
 *  - bought_through: an invoice made in sales, pos, ecommerce or
 *    subscriptions;
 *  - last_purchase: within or over last_purchase_days days, or never;
 *  - subscription_plan_ids, subscription_statuses: a subscription on one of
 *    the plans, in one of the statuses, as the Subscriptions app shows them.
 *
 * Phase B3c's: audience_fields, conditions on their values in the Audience
 * fields, each met - checked and kept tidy by AudienceFieldRuleService.
 */
final class AudienceFilters
{
    public const ROLES = ['customer', 'supplier'];

    public const MATCHES = ['any', 'all'];

    /** A contact's status on a channel, as the Overview counts it. */
    public const STATUSES = ['subscribed', 'pending', 'unsubscribed', 'suppressed', 'invalid', 'not_set'];

    public const NOT_SET = 'not_set';

    /** The most values one rule may have. */
    public const MAX_VALUES = 50;

    /** Phase B3a: the apps a purchase is made through, by the family of the one that issued its invoice. */
    public const SOURCES = ['sales', 'pos', 'ecommerce', 'subscriptions'];

    /** When a contact last bought: in the last N days, more than N days ago, never. */
    public const LAST_PURCHASE = ['within', 'over', 'never'];

    /** A subscription's status as the Subscriptions app shows it - a draft is not one yet. */
    public const SUBSCRIPTION_STATUSES = [
        CustomerSubscription::TRIALING, CustomerSubscription::ACTIVE, CustomerSubscription::PAST_DUE, CustomerSubscription::PAUSED,
        CustomerSubscription::SUSPENDED, CustomerSubscription::CANCELLATION_SCHEDULED, CustomerSubscription::EXPIRED, CustomerSubscription::CANCELLED,
    ];

    /** The most days a period or a last purchase goes back: ten years. */
    public const MAX_DAYS = 3650;

    /**
     * $filters - validated, see SaveAudienceFiltersRequest - as they are
     * kept: only the rules set, in the form's order; each value once - ids
     * and months as numbers, in order; cities and tags trimmed, once whatever
     * their case, as typed first; consent's statuses in the Overview's order.
     */
    public static function normalize(array $filters): array
    {
        $kept = [];
        $list = fn (string $key) => array_values(array_unique(array_map('strval', $filters[$key] ?? [])));
        $ids  = function (string $key) use ($filters): array {
            $values = array_values(array_unique(array_map('intval', $filters[$key] ?? [])));
            sort($values);

            return $values;
        };
        $text = function (string $key) use ($filters): array {
            $values = [];
            foreach ($filters[$key] ?? [] as $value) {
                $value = trim((string) $value);
                if ($value !== '') {
                    $values[mb_strtolower($value)] ??= $value;
                }
            }

            return array_values($values);
        };

        $rules = [
            'contact_types'      => array_values(array_intersect(['individual', 'business'], $list('contact_types'))),
            'roles'              => array_values(array_intersect(self::ROLES, $list('roles'))),
            'countries'          => $list('countries'),
            'cities'             => $text('cities'),
            'languages'          => $list('languages'),
            'tags'               => $text('tags'),
            'customer_group_ids' => $ids('customer_group_ids'),
            'lead_source_ids'    => $ids('lead_source_ids'),
        ];
        foreach ($rules as $key => $values) {
            if ($values !== []) {
                $kept[$key] = $values;
            }
            if ($key === 'tags' && $values !== []) {
                $kept['tags_match'] = ($filters['tags_match'] ?? 'any') === 'all' ? 'all' : 'any';
            }
        }

        $consent  = is_array($filters['consent'] ?? null) ? $filters['consent'] : [];
        $statuses = array_values(array_intersect(self::STATUSES, $consent['statuses'] ?? []));
        if (filled($consent['channel'] ?? null) && $statuses !== []) {
            $kept['consent'] = ['channel' => (string) $consent['channel'], 'statuses' => $statuses];
        }

        $months = $ids('birthday_months');
        if ($months !== []) {
            $kept['birthday_months'] = $months;
        }

        // Phase B3c: the conditions on the Audience fields, checked and tidied before (see AudienceFieldRuleService).
        $fields = empty($filters['audience_fields']) ? [] : ['audience_fields' => array_values($filters['audience_fields'])];

        return [...$kept, ...self::activity($filters, $ids), ...$fields];
    }

    /**
     * Phase B3a's rules, kept as the others are: the period only with a rule
     * it counts for; at least no purchases, or nothing spent, no rule - at
     * most none, a rule; amounts with two decimals.
     */
    private static function activity(array $filters, callable $ids): array
    {
        $kept   = [];
        $number = fn (string $key) => is_numeric($filters[$key] ?? null) ? $filters[$key] : null;

        foreach (['purchases_min', 'purchases_max'] as $key) {
            if (($value = $number($key)) !== null && ($key === 'purchases_max' || (int) $value > 0)) {
                $kept[$key] = (int) $value;
            }
        }
        foreach (['spent_min', 'spent_max'] as $key) {
            if (($value = $number($key)) !== null && ($key === 'spent_max' || (float) $value > 0)) {
                $kept[$key] = number_format((float) $value, 2, '.', '');
            }
        }
        foreach (['bought_item_ids', 'bought_category_ids', 'bought_brand_ids'] as $key) {
            if (($values = $ids($key)) !== []) {
                $kept[$key] = $values;
            }
        }
        $through = array_values(array_intersect(self::SOURCES, $filters['bought_through'] ?? []));
        if ($through !== []) {
            $kept['bought_through'] = $through;
        }
        if ($kept !== [] && ($days = $number('purchase_days')) !== null) {
            $kept = ['purchase_days' => (int) $days, ...$kept];
        }

        $last = $filters['last_purchase'] ?? null;
        if (in_array($last, self::LAST_PURCHASE, true) && ($last === 'never' || $number('last_purchase_days') !== null)) {
            $kept['last_purchase'] = $last;
            if ($last !== 'never') {
                $kept['last_purchase_days'] = (int) $number('last_purchase_days');
            }
        }

        if (($planIds = $ids('subscription_plan_ids')) !== []) {
            $kept['subscription_plan_ids'] = $planIds;
        }
        $statuses = array_values(array_intersect(self::SUBSCRIPTION_STATUSES, $filters['subscription_statuses'] ?? []));
        if ($statuses !== []) {
            $kept['subscription_statuses'] = $statuses;
        }

        return $kept;
    }
}
