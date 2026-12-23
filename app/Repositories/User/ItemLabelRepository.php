<?php

namespace App\Repositories\User;

use App\Enums\ItemLabel;
use App\Models\User\Audience;
use App\Models\User\ItemBrand;
use App\Models\User\ItemCategory;
use App\Models\User\ShippingMethod;
use App\Models\User\Workspace;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A business's item categories and brands (see ItemLabel). Every lookup is
 * scoped to the business, so another business's is simply not found.
 */
class ItemLabelRepository
{
    /** The whole list, alphabetical, each with how many items carry it. Not paginated: a business has tens. */
    public function allFor(Workspace $workspace, ItemLabel $label): Collection
    {
        return $label->model()::where('workspace_id', $workspace->id)
            ->withCount('items')
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    public function findFor(Workspace $workspace, ItemLabel $label, int $id): ItemCategory|ItemBrand|null
    {
        return $label->model()::where('workspace_id', $workspace->id)->withCount('items')->find($id);
    }

    /** $row as it stands, with how many items carry it, held until the transaction ends. */
    public function lock(ItemCategory|ItemBrand $row): ItemCategory|ItemBrand
    {
        return $row->newQuery()->lockForUpdate()->findOrFail($row->id)->loadCount('items');
    }

    /** The one named $name, whatever its case. */
    public function findNamed(Workspace $workspace, ItemLabel $label, string $name): ItemCategory|ItemBrand|null
    {
        return $label->model()::where('workspace_id', $workspace->id)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();
    }

    public function create(Workspace $workspace, ItemLabel $label, string $name): ItemCategory|ItemBrand
    {
        return $label->model()::create(['workspace_id' => $workspace->id, 'name' => $name])->loadCount('items');
    }

    /** The one named $name - made when the business has none yet (an import). */
    public function findOrCreateNamed(Workspace $workspace, ItemLabel $label, string $name): ItemCategory|ItemBrand
    {
        return $this->findNamed($workspace, $label, $name) ?? $label->model()::create(['workspace_id' => $workspace->id, 'name' => $name]);
    }

    public function update(ItemCategory|ItemBrand $row, array $data): ItemCategory|ItemBrand
    {
        $row->update($data);

        return $row;
    }

    /**
     * What but its items points at the business's $label rows (Doc 11 section
     * 18), whatever its status: each kind of record, in the words for one,
     * with the ids of the rows it points at.
     *
     * @return array<string, list<int>>
     */
    public function chosen(Workspace $workspace, ItemLabel $label): array
    {
        $column   = $label->chosenColumn();
        $category = $label === ItemLabel::Category;
        $in       = fn (string $table, string $key, string $parent): array => DB::table($table)
            ->join($parent, "{$parent}.id", '=', "{$table}.{$key}")
            ->where("{$parent}.workspace_id", $workspace->id)
            ->whereNotNull("{$table}.{$column}")
            ->distinct()
            ->pluck("{$table}.{$column}")
            ->all();
        $audiences = Audience::query()->where('workspace_id', $workspace->id)->whereNotNull('filters')->get(['id', 'filters'])
            ->flatMap(fn (Audience $audience) => $audience->filters[$category ? 'bought_category_ids' : 'bought_brand_ids'] ?? []);

        return array_map(fn (array $ids) => array_map(intval(...), $ids), [
            'a price list'            => $in('price_list_rules', 'price_list_id', 'price_lists'),
            'a loyalty programme'     => [...$in('loyalty_earning_rules', 'programme_id', 'loyalty_programmes'), ...$in('loyalty_programme_exclusions', 'programme_id', 'loyalty_programmes')],
            'a coupon'                => $in('loyalty_coupon_items', 'coupon_id', 'loyalty_coupons'),
            'an online discount'      => $category ? $in('ecommerce_discount_categories', 'ecommerce_discount_id', 'ecommerce_discounts') : [],
            'a shipping method'       => $category ? ShippingMethod::query()->where('workspace_id', $workspace->id)->whereNotNull('category_ids')->get(['id', 'category_ids'])->flatMap(fn (ShippingMethod $method) => $method->category_ids ?? [])->all() : [],
            'an online collection'    => $category ? [] : DB::table('catalog_collections')->where('workspace_id', $workspace->id)->whereNotNull($column)->pluck($column)->all(),
            'an audience'             => $audiences->all(),
        ]);
    }

    /** A category goes with its online side (Doc 19 Phase B2), through that side's model so its picture goes too. */
    public function delete(ItemCategory|ItemBrand $row): void
    {
        if ($row instanceof ItemCategory) {
            $row->catalogCategory?->delete();
        }

        $row->delete();
    }
}
