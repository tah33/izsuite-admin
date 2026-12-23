<?php

namespace App\Services\Admin;

use App\Models\Admin\FeatureFlag;
use App\Models\User\User;
use App\Repositories\Admin\FeatureFlagRepository;
use App\Repositories\Admin\StaffRepository;
use App\Repositories\Billing\PackageRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\Features;
use App\Support\Countries;
use App\Support\FeatureCatalog;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Admin > Feature Flags (Doc 15 section 15.12 - Phase E1): the features the
 * app asks about (FeatureCatalog), each with its flag: made, changed,
 * switched on or off at once - the emergency switch, which makes a flag for a
 * feature without one - and removed, a feature released being on for
 * everyone again. Every change is in the audit log, and counts at once.
 */
class FeatureFlagAdminService
{
    public function __construct(
        protected FeatureFlagRepository $flags,
        protected StaffRepository $staff,
        protected PackageRepository $packages,
        protected Features $features,
    ) {}

    /**
     * The page's rows, by $filters: each feature with its flag, if it has
     * one, and where it stands now - then any flag of no feature listed,
     * made before the list was kept: nothing asks for it.
     *
     * @return Collection<int, array{key: string, name: string, part: ?string, off: ?string, flag: ?FeatureFlag, state: string}>
     */
    public function rows(array $filters): Collection
    {
        $flags = $this->flags->withResponsible()->keyBy('key');
        $now   = now();
        $words = Str::lower(trim((string) ($filters['search'] ?? '')));

        return collect(FeatureCatalog::all())
            ->map(fn (array $feature, string $key) => ['key' => $key, 'name' => $feature['name'], 'part' => $feature['part'], 'off' => $feature['off'], 'flag' => $flags->get($key)])
            ->concat($flags->reject(fn (FeatureFlag $flag) => FeatureCatalog::has($flag->key))
                ->map(fn (FeatureFlag $flag) => ['key' => $flag->key, 'name' => $flag->name, 'part' => null, 'off' => null, 'flag' => $flag]))
            ->map(fn (array $row) => [...$row, 'state' => $row['flag']?->stateAt($now) ?? (FeatureCatalog::isReleased($row['key']) ? 'everyone' : 'unreleased')])
            ->filter(fn (array $row) => $words === '' || Str::contains(Str::lower("{$row['key']} {$row['name']} {$row['part']} {$row['flag']?->name}"), $words))
            ->filter(fn (array $row) => match ($filters['flag'] ?? null) {
                'with'    => $row['flag'] !== null,
                'without' => $row['flag'] === null,
                default   => true,
            })
            ->values();
    }

    /** What the form offers for flag $id, or for a new one of feature $key: the feature, its flag with its businesses written out, and the admins, plans and countries. */
    public function form(?int $id = null, ?string $key = null): array
    {
        $flag = $id ? $this->find($id) : null;
        $key ??= $flag?->key;

        abort_if($flag === null && ! FeatureCatalog::has((string) $key), 404);

        return [
            'flag'       => $flag,
            'key'        => $key,
            'feature'    => FeatureCatalog::all()[$key] ?? null,
            'released'   => FeatureCatalog::isReleased($key),
            'businesses' => $flag ? implode("\n", $this->flags->businessLabels($flag->businesses ?? [])) : '',
            'staff'      => $this->staff->active(),
            'plans'      => $this->packages->allByRank(),
            'countries'  => Countries::all(),
        ];
    }

    public function create(array $data, User $admin): FeatureFlag
    {
        $flag = $this->flags->create([...$this->clean($data), 'created_by' => $admin->id]);

        $this->features->forget();
        ActivityLogService::record('created', "Added feature flag {$flag->key}, ".$flag->status, $flag, null, $admin);

        return $flag;
    }

    public function update(int $id, array $data, User $admin): FeatureFlag
    {
        $flag = $this->flags->update($this->find($id), $this->clean($data));

        $this->features->forget();
        ActivityLogService::record('updated', "Changed feature flag {$flag->key}, ".$flag->status, $flag, null, $admin);

        return $flag;
    }

    /**
     * Switches feature $key on or off at once - off, the emergency switch,
     * overriding its flag's audience and days. A feature without a flag gets
     * one, which reaches every business when it is on.
     */
    public function switch(string $key, bool $on, User $admin): FeatureFlag
    {
        $status = $on ? FeatureFlag::ON : FeatureFlag::OFF;
        $flag   = $this->flags->findByKey($key);

        abort_if($flag === null && ! FeatureCatalog::has($key), 404);

        $flag = $flag
            ? $this->flags->update($flag, ['status' => $status])
            : $this->flags->create(['key' => $key, 'name' => FeatureCatalog::all()[$key]['name'], 'status' => $status, 'percentage' => 100, 'responsible_id' => $admin->id, 'created_by' => $admin->id]);

        $this->features->forget();
        ActivityLogService::record($flag->wasRecentlyCreated ? 'created' : 'updated', "Switched feature flag {$flag->key} ".$flag->status, $flag, null, $admin);

        return $flag;
    }

    /**
     * Removed: a feature released is on for every business again; any other
     * is off, so its flag goes only once off. Nothing made with it goes.
     * What came of it, in words.
     */
    public function delete(int $id, User $admin): string
    {
        $flag     = $this->find($id);
        $released = FeatureCatalog::isReleased($flag->key);

        if ($flag->status === FeatureFlag::ON && ! $released) {
            throw ValidationException::withMessages(['flag' => "Switch {$flag->key} off before deleting it."]);
        }

        $this->flags->delete($flag);

        $this->features->forget();
        ActivityLogService::record('deleted', "Deleted feature flag {$flag->key}", null, null, $admin);

        return $released ? "{$flag->name} has no flag any more: it is on for every business." : 'The feature flag is deleted.';
    }

    private function find(int $id): FeatureFlag
    {
        return $this->flags->find($id) ?? abort(404);
    }

    /**
     * The businesses as written - BW- IDs or plain ones, a name after each
     * allowed, on lines or with commas - as IDs, each a business; lists left
     * empty as null; who is responsible, staff who may sign in.
     */
    private function clean(array $data): array
    {
        preg_match_all('/^\s*(?:BW-?)?0*(\d+)|,\s*(?:BW-?)?0*(\d+)/im', (string) ($data['businesses'] ?? ''), $found);
        $ids     = array_values(array_unique(array_map('intval', array_filter([...$found[1], ...$found[2]], 'strlen'))));
        $unknown = array_diff($ids, $this->flags->businessIds($ids));

        if ($unknown !== []) {
            throw ValidationException::withMessages(['businesses' => 'No business has the ID '.sprintf('BW-%06d', reset($unknown)).'.']);
        }

        if (filled($data['responsible_id'] ?? null) && ! $this->staff->active()->contains('id', (int) $data['responsible_id'])) {
            throw ValidationException::withMessages(['responsible_id' => 'Choose an admin who may sign in.']);
        }

        return [
            ...$data,
            'businesses'     => $ids ?: null,
            'countries'      => ! empty($data['countries']) ? array_values($data['countries']) : null,
            'packages'       => ! empty($data['packages']) ? array_values($data['packages']) : null,
            'responsible_id' => filled($data['responsible_id'] ?? null) ? (int) $data['responsible_id'] : null,
        ];
    }
}
