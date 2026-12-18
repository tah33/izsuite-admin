<?php

namespace App\Services\Api\Loyalty;

use App\Enums\ItemLabel;
use App\Models\User\LoyaltyEarningRule;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerGroupRepository;
use App\Repositories\User\ItemLabelRepository;
use App\Repositories\User\ItemRepository;
use App\Repositories\User\LocationRepository;
use App\Services\Shared\WorkspaceAccess;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Doc 21 Phase F1a: what a loyalty programme is made of, checked - its
 * locations among the user's, its customer groups, and its earning rules
 * and exclusions naming the business's own items, categories and brands.
 */
class LoyaltyProgrammeParts
{
    /** What a rule of each kind names. */
    private const NOUNS = [LoyaltyEarningRule::ITEM => 'item', LoyaltyEarningRule::CATEGORY => 'category', LoyaltyEarningRule::BRAND => 'brand'];

    public function __construct(
        protected ItemRepository $items,
        protected ItemLabelRepository $labels,
        protected LocationRepository $locations,
        protected CustomerGroupRepository $groups,
        protected WorkspaceAccess $access,
    ) {}

    /** Its locations: none for every location - for a member who may use every one - else $ids among the user's, switched on. */
    public function locations(Workspace $workspace, bool $every, array $ids): array
    {
        if ($every) {
            return $this->access->locations() === null ? [] : throw ValidationException::withMessages([
                'all_locations' => 'Choose some of your locations: a programme for every location is for those who may use every one.',
            ]);
        }

        $ids    = $this->distinct($ids);
        $usable = $this->locations->activeFor($workspace)->pluck('id')->filter(fn (int $id) => $this->access->usesLocation($id))->all();

        if ($ids === []) {
            throw ValidationException::withMessages(['location_ids' => 'Choose its locations, or every location.']);
        }

        return array_diff($ids, $usable) === [] ? $ids : throw ValidationException::withMessages(['location_ids' => 'Choose among your locations that are switched on.']);
    }

    /** Its customer groups: none for every customer, else $ids among the business's. */
    public function groups(Workspace $workspace, bool $every, array $ids): array
    {
        if ($every) {
            return [];
        }

        $ids = $this->distinct($ids);

        if ($ids === []) {
            throw ValidationException::withMessages(['group_ids' => 'Choose its customer groups, or every customer.']);
        }

        return array_diff($ids, $this->groups->list($workspace, null)->pluck('id')->all()) === [] ? $ids : throw ValidationException::withMessages([
            'group_ids' => "Choose among the business's customer groups.",
        ]);
    }

    /** $rules as rows: an item, a category or a brand of the business where the kind names one - each once - and the other kinds once each. */
    public function rules(Workspace $workspace, array $rules): array
    {
        $rows = [];
        $seen = [];

        foreach (array_values($rules) as $index => $rule) {
            $kind    = $rule['kind'];
            $column  = LoyaltyEarningRule::SUBJECTS[$kind] ?? null;
            $subject = $column === null ? null : (int) $rule[$column];

            if (isset($seen[$kind.':'.$subject])) {
                throw ValidationException::withMessages(["rules.{$index}.kind" => $column === null
                    ? 'It has a '.Str::lower(LoyaltyEarningRule::KINDS[$kind]).' rule already.'
                    : 'It has a rule for this '.self::NOUNS[$kind].' already.']);
            }

            $seen[$kind.':'.$subject] = true;
            $rows[]                   = [
                'kind'             => $kind,
                'item_id'          => $kind === LoyaltyEarningRule::ITEM ? $subject : null,
                'item_category_id' => $kind === LoyaltyEarningRule::CATEGORY ? $subject : null,
                'item_brand_id'    => $kind === LoyaltyEarningRule::BRAND ? $subject : null,
                'min_quantity'     => $kind === LoyaltyEarningRule::QUANTITY ? (int) $rule['min_quantity'] : null,
                'points'           => (int) $rule['points'],
            ];
        }

        $this->known($workspace, $rows, 'rules');

        return $rows;
    }

    /** $exclusions as rows: each an item, a category or a brand of the business - the same twice kept once. */
    public function exclusions(Workspace $workspace, array $exclusions): array
    {
        return $this->subjects($workspace, $exclusions, 'exclusions');
    }

    /** $subjects, sent as $field, as rows: each an item, a category or a brand of the business - the same twice kept once (Phase G1a: a coupon's items too). */
    public function subjects(Workspace $workspace, array $subjects, string $field): array
    {
        $rows = [];

        foreach (array_values($subjects) as $index => $subject) {
            $named = array_filter(array_intersect_key($subject, array_flip(LoyaltyEarningRule::SUBJECTS)), fn ($id) => $id !== null);

            if (count($named) !== 1) {
                throw ValidationException::withMessages(["{$field}.{$index}" => 'Choose an item, a category or a brand.']);
            }

            $row = ['item_id' => null, 'item_category_id' => null, 'item_brand_id' => null, array_key_first($named) => (int) reset($named)];

            if (! in_array($row, $rows, true)) {
                $rows[] = $row;
            }
        }

        $this->known($workspace, $rows, $field);

        return $rows;
    }

    /** Refused unless every item, category and brand $rows name is the business's. */
    private function known(Workspace $workspace, array $rows, string $field): void
    {
        $items      = $this->distinct(array_filter(array_column($rows, 'item_id')));
        $categories = $this->distinct(array_filter(array_column($rows, 'item_category_id')));
        $brands     = $this->distinct(array_filter(array_column($rows, 'item_brand_id')));

        if ($items !== [] && $this->items->namesOf($workspace, $items)->count() !== count($items)) {
            throw ValidationException::withMessages([$field => "Choose among the business's items."]);
        }

        if ($categories !== [] && array_diff($categories, $this->labels->allFor($workspace, ItemLabel::Category)->pluck('id')->all()) !== []) {
            throw ValidationException::withMessages([$field => "Choose among the business's categories."]);
        }

        if ($brands !== [] && array_diff($brands, $this->labels->allFor($workspace, ItemLabel::Brand)->pluck('id')->all()) !== []) {
            throw ValidationException::withMessages([$field => "Choose among the business's brands."]);
        }
    }

    /** $ids as distinct integers. */
    private function distinct(array $ids): array
    {
        return array_values(array_unique(array_map('intval', $ids)));
    }
}
