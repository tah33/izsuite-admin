<?php

namespace App\Repositories\User;

use App\Models\User\LoyaltyEarningRule;
use App\Models\User\LoyaltyProgramme;
use App\Models\User\LoyaltyProgrammeExclusion;
use App\Models\User\Workspace;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Doc 21 Phase F1a: the loyalty programmes, with their locations, customer groups, earning rules and exclusions. */
class LoyaltyProgrammeRepository
{
    public const PER_PAGE = 25;

    private const PEOPLE = 'id,first_name,last_name';

    /**
     * A page of $workspace's programmes, the newest first: those for every
     * location or one in $filters['location_ids'] (every one for null),
     * whose name has its search, and with its status - the archived only
     * when asked for.
     */
    public function list(Workspace $workspace, array $filters, int $page): LengthAwarePaginator
    {
        $search = $filters['search'] ?? null;
        $status = $filters['status'] ?? null;

        return $this->seen(LoyaltyProgramme::query(), $filters['location_ids'])
            ->where('workspace_id', $workspace->id)
            ->when(filled($search), fn (Builder $query) => $query->where('name', 'like', '%'.addcslashes(trim($search), '%_\\').'%'))
            ->when($status, fn (Builder $query) => $query->where('status', $status), fn (Builder $query) => $query->where('status', '!=', LoyaltyProgramme::ARCHIVED))
            ->with(['locations:id,name', 'updater:'.self::PEOPLE])
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);
    }

    /** Programme $id of $workspace, seen at $locationIds (every one for null), with what it is made of and who changed it. */
    public function findFor(Workspace $workspace, int $id, ?array $locationIds): ?LoyaltyProgramme
    {
        return $this->seen(LoyaltyProgramme::query(), $locationIds)
            ->where('workspace_id', $workspace->id)
            ->with([
                'locations:id,name', 'groups:id,name', 'creator:'.self::PEOPLE, 'updater:'.self::PEOPLE,
                'rules.item:id,name', 'rules.category:id,name', 'rules.brand:id,name',
                'exclusions.item:id,name', 'exclusions.category:id,name', 'exclusions.brand:id,name',
            ])
            ->find($id);
    }

    public function create(array $data): LoyaltyProgramme
    {
        return LoyaltyProgramme::create($data);
    }

    public function update(LoyaltyProgramme $programme, array $data): void
    {
        $programme->update($data);
    }

    public function delete(LoyaltyProgramme $programme): void
    {
        $programme->delete();
    }

    /** $programme again, held until the transaction ends. */
    public function locked(LoyaltyProgramme $programme): ?LoyaltyProgramme
    {
        return LoyaltyProgramme::query()->lockForUpdate()->find($programme->id);
    }

    /** $programme's locations: $ids, none for every location. */
    public function syncLocations(LoyaltyProgramme $programme, array $ids): void
    {
        $programme->locations()->sync($ids);
    }

    /** $programme's customer groups: $ids, none for every customer. */
    public function syncGroups(LoyaltyProgramme $programme, array $ids): void
    {
        $programme->groups()->sync($ids);
    }

    /** $programme's earning rules replaced by $rows. */
    public function replaceRules(LoyaltyProgramme $programme, array $rows): void
    {
        LoyaltyEarningRule::query()->where('programme_id', $programme->id)->delete();

        foreach ($rows as $row) {
            LoyaltyEarningRule::create([...$row, 'programme_id' => $programme->id]);
        }
    }

    /** $programme's exclusions replaced by $rows. */
    public function replaceExclusions(LoyaltyProgramme $programme, array $rows): void
    {
        LoyaltyProgrammeExclusion::query()->where('programme_id', $programme->id)->delete();

        foreach ($rows as $row) {
            LoyaltyProgrammeExclusion::create([...$row, 'programme_id' => $programme->id]);
        }
    }

    /**
     * Up to $limit active or paused programmes, of any business, whose last
     * day is before $day - each business's own today is checked after - with
     * their business: the earliest last days first.
     */
    public function endingBefore(CarbonInterface $day, int $limit): Collection
    {
        return LoyaltyProgramme::query()
            ->whereIn('status', [LoyaltyProgramme::ACTIVE, LoyaltyProgramme::PAUSED])
            ->whereNotNull('ends_on')
            ->where('ends_on', '<', $day->toDateString())
            ->with('workspace')
            ->orderBy('ends_on')
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    /** $query held to the programmes for every location, or for one of $locationIds - every programme for null. */
    private function seen(Builder $query, ?array $locationIds): Builder
    {
        return $query->when($locationIds !== null, fn (Builder $query) => $query->where(fn (Builder $query) => $query
            ->where('all_locations', true)
            ->orWhereHas('locations', fn (Builder $query) => $query->whereIn('locations.id', $locationIds))));
    }
}
