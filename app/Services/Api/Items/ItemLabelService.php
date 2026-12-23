<?php

namespace App\Services\Api\Items;

use App\Enums\ItemLabel;
use App\Models\User\ItemBrand;
use App\Models\User\ItemCategory;
use App\Models\User\Workspace;
use App\Repositories\User\ItemLabelRepository;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Shared\ActivityLogService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Settings > Items: the business's categories and brands (Doc 04 sections 6
 * and 7). A new one can also be made from the item form, where it is picked.
 * One in use is switched off rather than deleted (Doc 11 section 18).
 *
 * Brands are kept whether or not the business uses them: turning Brand
 * Management off only hides them.
 */
class ItemLabelService
{
    use RefusesConflicts;

    public function __construct(
        protected ItemLabelRepository $itemLabelRepository,
    ) {}

    /** The list, each knowing whether it is in use: on an item, or chosen in a price list, a coupon and the like. */
    public function list(Workspace $workspace, ItemLabel $label): Collection
    {
        $chosen = array_flip(array_merge(...array_values($this->itemLabelRepository->chosen($workspace, $label))));

        return $this->itemLabelRepository->allFor($workspace, $label)
            ->each(fn (ItemCategory|ItemBrand $row) => $row->setAttribute('in_use', $row->items_count > 0 || isset($chosen[$row->id])));
    }

    public function create(Workspace $workspace, ItemLabel $label, string $name): ItemCategory|ItemBrand
    {
        $row = $this->itemLabelRepository->create($workspace, $label, $name);

        // Logged here, by name, so LogApiWriteActivity does not add its own
        // vaguer "POST api/v1/item-categories" entry for the same request.
        ActivityLogService::record('created', "Added item {$label->noun()} {$this->quoted($row)}", $row, ['source' => 'api']);

        return $row->setAttribute('in_use', false);
    }

    /**
     * Its name, or whether it is switched off. A new name shows on every item
     * that carries it - nothing is copied onto items. Switched off, its items
     * keep it and no other item is given it.
     */
    public function update(Workspace $workspace, ItemLabel $label, int $id, array $data): ItemCategory|ItemBrand
    {
        $row = $this->findOwned($workspace, $label, $id);

        $this->itemLabelRepository->update($row, $data);

        ActivityLogService::record('updated', match (true) {
            ! $row->wasChanged('is_active') => "Updated item {$label->noun()} {$this->quoted($row)}",
            $row->is_active                 => "Switched on item {$label->noun()} {$this->quoted($row)}",
            default                         => "Switched off item {$label->noun()} {$this->quoted($row)}",
        }, $row, [
            'source' => 'api',
            'fields' => array_keys(array_diff_key($row->getChanges(), ['updated_at' => true])),
        ]);

        return $row->setAttribute('in_use', $row->items_count > 0 || $this->placesOf($workspace, $label, $row) !== []);
    }

    /** Only one that nothing uses is deleted (Doc 11 section 18). */
    public function delete(Workspace $workspace, ItemLabel $label, int $id): void
    {
        $row = $this->findOwned($workspace, $label, $id);

        DB::transaction(function () use ($workspace, $label, $row): void {
            $locked = $this->itemLabelRepository->lock($row);
            $places = $this->placesOf($workspace, $label, $locked);

            if ($locked->items_count > 0) {
                array_unshift($places, $locked->items_count === 1 ? '1 item' : "{$locked->items_count} items");
            }

            if ($places !== []) {
                $this->refuse("{$this->quoted($locked)} is used by ".Arr::join($places, ', ', ' and ').', so it cannot be deleted. Switch it off instead.');
            }

            $this->itemLabelRepository->delete($locked);
        });

        ActivityLogService::record('deleted', "Deleted item {$label->noun()} {$this->quoted($row)}", $row, ['source' => 'api']);
    }

    /**
     * What but its items uses $row, each in the words for one: "a price list".
     *
     * @return list<string>
     */
    private function placesOf(Workspace $workspace, ItemLabel $label, ItemCategory|ItemBrand $row): array
    {
        return array_keys(array_filter($this->itemLabelRepository->chosen($workspace, $label), fn (array $ids) => in_array($row->id, $ids, true)));
    }

    /** Another business's answers exactly like one that does not exist. */
    private function findOwned(Workspace $workspace, ItemLabel $label, int $id): ItemCategory|ItemBrand
    {
        return $this->itemLabelRepository->findFor($workspace, $label, $id)
            ?? abort(404, "{$label->label()} not found.");
    }

    /** The name, in quotes and cut down, so the log entry fits its 255-character column. */
    private function quoted(ItemCategory|ItemBrand $row): string
    {
        return '"'.Str::limit($row->name, 100).'"';
    }
}
