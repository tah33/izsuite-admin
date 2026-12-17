<?php

namespace App\Support;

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
 * Rules on activity - sales, purchases, subscriptions - come with Phase B3.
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

        return $kept;
    }
}
