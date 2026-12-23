<?php

namespace App\Repositories\Admin;

use App\Models\Admin\FeatureFlag;
use App\Models\User\Workspace;
use Illuminate\Database\Eloquent\Collection;

/** Feature flags (Doc 15 section 15.12 - Phase E1). */
class FeatureFlagRepository
{
    /** @return Collection<int, FeatureFlag> every flag, on or off - all Features needs to answer */
    public function all(): Collection
    {
        return FeatureFlag::get(['id', 'key', 'status', 'businesses', 'countries', 'packages', 'percentage', 'starts_at', 'ends_at']);
    }

    /** @return Collection<int, FeatureFlag> Admin > Feature Flags': every flag, the newest first, with who is responsible */
    public function withResponsible(): Collection
    {
        return FeatureFlag::with('responsible:id,first_name,last_name')->latest('id')->get();
    }

    public function find(int $id): ?FeatureFlag
    {
        return FeatureFlag::find($id);
    }

    public function findByKey(string $key): ?FeatureFlag
    {
        return FeatureFlag::where('key', $key)->first();
    }

    public function create(array $data): FeatureFlag
    {
        return FeatureFlag::create($data);
    }

    public function update(FeatureFlag $flag, array $data): FeatureFlag
    {
        $flag->update($data);

        return $flag;
    }

    public function delete(FeatureFlag $flag): void
    {
        $flag->delete();
    }

    /** @return list<int> which of $ids are businesses */
    public function businessIds(array $ids): array
    {
        return Workspace::whereIn('id', $ids)->pluck('id')->all();
    }

    /** @return array<int, string> $ids' businesses by ID, as BW- IDs and names */
    public function businessLabels(array $ids): array
    {
        return Workspace::whereIn('id', $ids)->get(['id', 'name'])->mapWithKeys(fn (Workspace $workspace) => [$workspace->id => $workspace->businessId().' '.$workspace->name])->all();
    }

    /** $workspace's country, from its business details. */
    public function countryOf(Workspace $workspace): ?string
    {
        return $workspace->businessSetting()->value('country');
    }
}
