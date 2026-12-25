<?php

namespace App\Repositories\Billing;

use App\Enums\Edition;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;

/**
 * The plans - Billing Starter, Standard and Premium - and which apps each one
 * includes (the package_apps table).
 */
class PackageRepository
{
    /** Every plan, lowest first. */
    public function allByRank(): Collection
    {
        return Package::orderBy('rank')->get();
    }

    /** Every plan, lowest first, with how many apps and businesses it has. */
    /** Every plan, lowest first, with its counts and the prices in force today (Doc 15 Phase C3a), by currency and cycle. */
    public function allByRankWithCounts(): Collection
    {
        $today = now()->toDateString();

        return Package::withCount(['apps', 'workspaces'])
            ->with(['prices' => fn ($prices) => $prices->whereDate('starts_on', '<=', $today)
                ->where(fn ($open) => $open->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today))
                ->orderBy('currency')->orderBy('cycle')])
            ->orderBy('rank')
            ->get();
    }

    /** @return SupportCollection<int, string> every plan, lowest first: id => name */
    public function namesByRank(): SupportCollection
    {
        return Package::orderBy('rank')->pluck('name', 'id');
    }

    public function findOrFail(int $id): Package
    {
        return Package::findOrFail($id);
    }

    /** Billing Starter - the plan every new business starts on. */
    public function starter(): ?Package
    {
        return Package::where('key', Package::STARTER)->first();
    }

    /** A plan still offered, by its key - one a business may subscribe to. */
    public function findOfferedByKey(string $key): ?Package
    {
        return Package::where('key', $key)->where('is_active', true)->first();
    }

    public function update(Package $package, array $data): Package
    {
        $package->update($data);

        return $package;
    }

    /** The name of the plan at $rank. */
    public function nameOfRank(int $rank): ?string
    {
        return Package::where('rank', $rank)->value('name');
    }

    /** Which plans include each app: app id => its package ids. */
    public function accessByApp(): SupportCollection
    {
        return DB::table('package_apps')->get()
            ->groupBy('app_id')
            ->map(fn ($rows) => $rows->pluck('package_id')->all());
    }

    /** @return array<int, int> app id => rank of the lowest plan that includes it */
    public function lowestRanks(): array
    {
        return DB::table('package_apps')
            ->join('packages', 'packages.id', '=', 'package_apps.package_id')
            ->groupBy('package_apps.app_id')
            ->selectRaw('package_apps.app_id as app_id, min(packages.`rank`) as lowest')
            ->pluck('lowest', 'app_id')
            ->map(fn ($rank) => (int) $rank)
            ->all();
    }

    /** @return array<int, Package> app id => the lowest active plan that includes it (Doc 13 section 5) */
    public function lowestPlans(): array
    {
        $plans = [];

        foreach (Package::where('is_active', true)->orderBy('rank')->with('apps:id')->get() as $package) {
            foreach ($package->apps as $app) {
                $plans[$app->id] ??= $package;
            }
        }

        return $plans;
    }

    /** @return array<int, string> app id => the name of the lowest active plan that includes it */
    public function lowestNames(): array
    {
        return array_map(fn (Package $package) => $package->name, $this->lowestPlans());
    }

    /** @return list<string> the apps ready to use that $to includes and $from does not, each once, by its highest edition there */
    public function appsAdded(?Package $from, Package $to): array
    {
        $had = $from?->apps()->pluck('apps.id') ?? collect();

        return $to->apps()->listed()->where('status', 'available')->orderBy('sort_order')->orderBy('name')->get()
            ->groupBy('family_key')
            ->map(fn (Collection $editions) => Application::primaryOf($editions))
            ->reject(fn (Application $app) => $had->contains($app->id))
            ->pluck('name')
            ->values()
            ->all();
    }

    /** The active plans, lowest first, each with the apps it includes - for the public Pricing page. */
    public function activeWithApps(): Collection
    {
        return Package::where('is_active', true)->orderBy('rank')->with(['apps' => fn ($query) => $query->listed()->orderBy('sort_order')->orderBy('name')])->get();
    }

    /** The plan's Lite apps that are listed and available. */
    public function availableLiteApps(Package $package): Collection
    {
        return $package->apps()
            ->where('edition', Edition::Lite)
            ->where('is_active', true)
            ->where('status', 'available')
            ->get();
    }

    /**
     * Replaces all of plan access with $rows - package_id and app_id each.
     *
     * @param  list<array{package_id: int, app_id: int}>  $rows
     */
    public function replaceAccess(array $rows): void
    {
        DB::table('package_apps')->delete();

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('package_apps')->insert($chunk);
        }
    }

    /**
     * Puts one app in $packageIds and in no other plan.
     *
     * @param  list<int>  $packageIds
     */
    public function setAppAccess(int $appId, array $packageIds): void
    {
        DB::table('package_apps')->where('app_id', $appId)->delete();

        DB::table('package_apps')->insert(array_map(fn ($id) => ['package_id' => $id, 'app_id' => $appId], $packageIds));
    }
}
