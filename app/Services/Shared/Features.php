<?php

namespace App\Services\Shared;

use App\Models\Admin\FeatureFlag;
use App\Models\User\Workspace;
use App\Repositories\Admin\FeatureFlagRepository;
use App\Support\FeatureCatalog;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Whether a feature is on (Doc 15 section 15.12 - Phase E1), as the code
 * asks: Features::enabled(FeatureCatalog::JOURNEYS, $workspace). Its flag
 * decides: switched on, it is on between its days for the businesses it
 * names, and for those in its countries and plans (none chosen: all) - a
 * share of them, the same ones each time; switched off, for nobody. Without
 * a flag, a feature released is on for everyone (FeatureCatalog). The app
 * gets a business's features with its navigation.
 */
class Features
{
    /** Every flag, kept a few minutes; a change in the admin forgets them. */
    public const CACHE_KEY = 'feature-flags:all';

    public const CACHE_SECONDS = 300;

    public function __construct(
        private FeatureFlagRepository $flags,
    ) {}

    /** Whether feature $key is on for $workspace - or, without one, for every business. */
    public static function enabled(string $key, ?Workspace $workspace = null): bool
    {
        return app(self::class)->isOn($key, $workspace);
    }

    public function isOn(string $key, ?Workspace $workspace = null): bool
    {
        $flag = $this->kept()->firstWhere('key', $key);

        return $flag === null ? FeatureCatalog::isReleased($key) : $this->reaches($flag, $workspace);
    }

    /** Refuses $request's route while it belongs to a feature that is off for $workspace. */
    public function authorizeRoute(Request $request, Workspace $workspace): void
    {
        $key = FeatureCatalog::ofRoute($request->route()?->getName());

        abort_if($key !== null && ! $this->isOn($key, $workspace), 403, FeatureCatalog::CLOSED);
    }

    /** @return list<string> the keys of the features on for $workspace */
    public function for(Workspace $workspace): array
    {
        return collect(FeatureCatalog::keys())->concat($this->kept()->pluck('key'))->unique()
            ->filter(fn (string $key) => $this->isOn($key, $workspace))
            ->sort()->values()->all();
    }

    /** Forgets the flags kept, so a change counts at once. */
    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /** @return Collection<int, FeatureFlag> */
    private function kept(): Collection
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, fn () => $this->flags->all());
    }

    private function reaches(FeatureFlag $flag, ?Workspace $workspace): bool
    {
        if ($flag->stateAt(now()) !== 'live') {
            return false;
        }

        // Without a business, only a flag on for every business is on.
        if ($workspace === null) {
            return empty($flag->countries) && empty($flag->packages) && $flag->percentage >= 100;
        }

        if (in_array($workspace->id, array_map('intval', $flag->businesses ?? []), true)) {
            return true;
        }

        return $flag->percentage > 0
            && (empty($flag->packages) || in_array($workspace->package?->key, $flag->packages, true))
            && (empty($flag->countries) || in_array($this->flags->countryOf($workspace), $flag->countries, true))
            && ($flag->percentage >= 100 || self::bucket($flag->key, $workspace->id) < $flag->percentage);
    }

    /** Where $workspaceId falls, 0 to 99, for flag $key: the same each time, and apart for each flag. */
    public static function bucket(string $key, int $workspaceId): int
    {
        return crc32("{$key}:{$workspaceId}") % 100;
    }
}
