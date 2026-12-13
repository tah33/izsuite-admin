<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\CustomerPlan;
use App\Models\User\CustomerPlanLine;
use App\Models\User\CustomerPlanVersion;
use App\Models\User\Item;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerPlanRepository;
use App\Repositories\User\CustomerSubscriptionSettingRepository;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\WorkspaceAccess;
use App\Support\Decimal;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Subscription plans (Doc 20 sections 20.5 to 20.8 - Phases A1 and A2): made,
 * as a draft or active; changed while not archived; made active, inactive,
 * archived and restored; deleted only while never active.
 *
 * A plan's code is unique in the business, in capitals. Its billing model
 * follows from its lines, and its amount is what one period comes to, its
 * lines at their starting quantities - metered usage and add-ons aside. A
 * new line or add-on needs an active item, and a metered one an active usage
 * metric.
 *
 * Prices are set by a member who may Manage Pricing. Without it, a member
 * who may Manage Plans makes and changes plans with their items' sales
 * prices: a line they add takes its item's, the prices a plan has stay -
 * tiers with them - a line is not made tiered, nor a tiered line otherwise,
 * and a plan of theirs is in the base currency.
 *
 * Once a plan has been active it is versioned (20.5): its first version is
 * kept as it is first made active, and each change after that alters its
 * terms makes the next - so a subscription keeps the version it was
 * activated on (Phase B). Its currency stays, and it is archived, never
 * deleted.
 *
 * Phase D2a: its proration policy (20.17), kept in each version like its
 * other terms - a new plan's from Settings → Customer Subscriptions, unless
 * it is given. A version kept before had none: no proration, as it billed.
 *
 * Phase E4b: its term, in billing periods, and its renewal (20.21), kept in
 * each version too - a version kept before had none: no term, as it ran.
 */
class CustomerPlanService
{
    use RefusesConflicts;

    public const PRICING = 'subscriptions.plans.pricing';

    private const FIELDS = ['code', 'name', 'description', 'currency', 'interval_count', 'interval_unit', 'timing', 'payment_terms', 'notes', 'trial_days', 'trial_auto_convert', 'trial_charges', 'proration', 'term_periods', 'renewal', 'renewal_price'];

    /** Phase D1: a plan's trial as one saved before it - or sent without it - has it: none. */
    private const TRIAL_DEFAULTS = ['trial_days' => 0, 'trial_auto_convert' => true, 'trial_charges' => CustomerPlan::TRIAL_CHARGES_AFTER];

    /** Where each status may go: from => [to => what it is called]. */
    private const MOVES = [
        CustomerPlan::DRAFT    => [CustomerPlan::ACTIVE => 'activated'],
        CustomerPlan::ACTIVE   => [CustomerPlan::INACTIVE => 'made inactive', CustomerPlan::ARCHIVED => 'archived'],
        CustomerPlan::INACTIVE => [CustomerPlan::ACTIVE => 'activated', CustomerPlan::ARCHIVED => 'archived'],
        CustomerPlan::ARCHIVED => [CustomerPlan::INACTIVE => 'restored as inactive'],
    ];

    /** A version's line as Phase A1 kept it, without what Phase A2 adds: the same terms as these. */
    private const LINE_DEFAULTS = ['usage_metric_id' => null, 'included_quantity' => null, 'tiers' => [], 'discountable' => true, 'charge_kind' => null];

    /** A version's line's names, which may change apart from the plan. */
    private const NAMES = ['item', 'usage_metric', 'usage_unit'];

    private const TIERS_PRICED = 'Its tiers are set by someone who may manage pricing.';

    public function __construct(
        protected CustomerPlanRepository $plans,
        protected CustomerSubscriptionSettingRepository $settings,
        protected WorkspaceAccess $access,
        protected CustomerPlanPricing $pricing,
    ) {}

    public function list(Workspace $workspace, array $filters, int $perPage): LengthAwarePaginator
    {
        return $this->plans->paginateFor($workspace, $filters, $perPage);
    }

    public function find(Workspace $workspace, int $id): CustomerPlan
    {
        return $this->plans->findFor($workspace, $id) ?? abort(404, 'Plan not found.');
    }

    /**
     * What a new plan starts with: Settings → Customer Subscriptions' interval
     * and timing, in the base currency.
     *
     * @return array{currency: string, interval_count: int, interval_unit: string, timing: string}
     */
    public function defaults(Workspace $workspace): array
    {
        $settings = $this->settings->forWorkspace($workspace);

        return [
            'currency'       => $workspace->base_currency,
            'interval_count' => $settings->default_interval_count,
            'interval_unit'  => $settings->default_interval_unit,
            'timing'         => $settings->default_timing,
            ...self::TRIAL_DEFAULTS,
            'proration'      => $settings->default_proration,
        ];
    }

    /** $data is validated (see SaveCustomerPlanRequest): a draft, or an active plan at once. */
    public function create(Workspace $workspace, User $user, array $data): CustomerPlan
    {
        $canPrice = $this->access->allows($user, $workspace, self::PRICING);
        $fields   = $this->fields($data);

        // Phase D2a: none given, the settings' - a plan changed keeps its own.
        $fields['proration'] ??= $this->settings->forWorkspace($workspace)->default_proration;

        $this->checkCode($workspace, $fields['code']);

        if (! $canPrice && $fields['currency'] !== $workspace->base_currency) {
            throw ValidationException::withMessages(['currency' => 'A plan in another currency is priced by someone who may manage pricing.']);
        }

        $lines  = $this->lines($workspace, $data['lines'], 'lines', collect(), $canPrice);
        $addons = $this->lines($workspace, $data['addons'] ?? [], 'addons', collect(), $canPrice);
        $active = ($data['status'] ?? CustomerPlan::DRAFT) === CustomerPlan::ACTIVE;

        $plan = DB::transaction(function () use ($workspace, $user, $fields, $lines, $addons, $active) {
            $plan = $this->plans->create($workspace, [
                ...$fields, ...$this->totals($lines),
                'status'       => $active ? CustomerPlan::ACTIVE : CustomerPlan::DRAFT,
                'activated_at' => $active ? now() : null,
                'created_by'   => $user->id,
                'updated_by'   => $user->id,
            ]);
            $this->plans->replaceLines($plan, [...$lines, ...$addons]);

            if ($active) {
                $this->plans->addVersion($plan, $plan->version, $this->snapshot($plan), $user->id);
            }

            return $plan;
        });

        ActivityLogService::record('created', "Added plan {$this->named($plan)}".($active ? ', active' : ', as a draft'), $plan, ['source' => 'api']);

        return $this->plans->loadShown($plan);
    }

    /**
     * $data is validated (see SaveCustomerPlanRequest). Its status is changed
     * apart (changeStatus).
     *
     * @return array{0: CustomerPlan, 1: int|null} the plan, and the version the change made - none while it was never active, or for no change
     */
    public function update(Workspace $workspace, int $id, User $user, array $data): array
    {
        $plan = $this->find($workspace, $id);

        if ($plan->status === CustomerPlan::ARCHIVED) {
            $this->refuse('An archived plan is kept as it is. Restore it to change it.');
        }

        $canPrice = $this->access->allows($user, $workspace, self::PRICING);
        $fields   = $this->fields($data);

        $this->checkCode($workspace, $fields['code'], $plan->id);

        if ($fields['currency'] !== $plan->currency && ($plan->hasBeenActive() || ! $canPrice)) {
            throw ValidationException::withMessages(['currency' => $plan->hasBeenActive()
                ? 'A plan keeps its currency once it has been active. Make another plan for another currency.'
                : 'A plan\'s currency is changed by someone who may manage pricing.']);
        }

        $saved   = $this->plans->linesOf($plan);
        $lines   = $this->lines($workspace, $data['lines'], 'lines', $saved, $canPrice);
        $addons  = $this->lines($workspace, $data['addons'] ?? [], 'addons', $saved, $canPrice);
        $version = null;

        DB::transaction(function () use ($plan, $user, $fields, $lines, $addons, &$version) {
            $this->plans->update($plan, [...$fields, ...$this->totals($lines), 'updated_by' => $user->id]);
            $this->plans->replaceLines($plan, [...$lines, ...$addons]);

            if ($plan->hasBeenActive()) {
                $version = $this->nextVersion($plan, $user);
            }
        });

        ActivityLogService::record('updated', "Updated plan {$this->named($plan)}".($version ? ", now version {$version}" : ''), $plan, ['source' => 'api']);

        return [$this->plans->loadShown($plan->refresh()), $version];
    }

    /**
     * Made active (its items and usage metrics active), inactive, archived or
     * restored (as inactive) - each only from where it may (MOVES). First
     * made active, a plan's first version is kept. Making it inactive or
     * archiving it cancels no subscription (20.5).
     *
     * @return array{0: CustomerPlan, 1: string} the plan, and what was done to it
     */
    public function changeStatus(Workspace $workspace, int $id, User $user, string $status): array
    {
        $plan = $this->find($workspace, $id);
        $done = self::MOVES[$plan->status][$status] ?? null;

        if ($done === null) {
            $this->refuse("A plan that is {$plan->status} cannot be made {$status}.");
        }

        if ($status === CustomerPlan::ACTIVE) {
            $this->checkActive($plan->lines->concat($plan->addons));
        }

        DB::transaction(function () use ($plan, $user, $status) {
            $first = $status === CustomerPlan::ACTIVE && ! $plan->hasBeenActive();

            $this->plans->update($plan, ['status' => $status, 'updated_by' => $user->id, ...($first ? ['activated_at' => now()] : [])]);

            if ($first) {
                $this->plans->addVersion($plan, $plan->version, $this->snapshot($plan), $user->id);
            }
        });

        ActivityLogService::record('updated', "Plan {$this->named($plan)} {$done}", $plan, ['source' => 'api']);

        return [$this->plans->loadShown($plan->refresh()), $done];
    }

    /** Only a plan never active: one that has been is archived instead, so what was made from it keeps it. */
    public function delete(Workspace $workspace, int $id): void
    {
        $plan = $this->find($workspace, $id);

        if ($plan->hasBeenActive()) {
            $this->refuse('This plan has been active, so it is kept. Archive it instead.');
        }

        $this->plans->delete($plan);

        ActivityLogService::record('deleted', "Deleted plan {$this->named($plan)}", $plan, ['source' => 'api']);
    }

    /** One of its versions, with its terms, lines and add-ons as they were. */
    public function version(Workspace $workspace, int $id, int $version): CustomerPlanVersion
    {
        return $this->plans->findVersion($this->find($workspace, $id), $version) ?? abort(404, 'Version not found.');
    }

    /** The plan's own fields, trimmed: its code in capitals, empty words as none. */
    private function fields(array $data): array
    {
        $fields = Arr::only($data, self::FIELDS);

        $fields['code'] = Str::upper(trim($fields['code']));
        $fields['name'] = trim($fields['name']);

        foreach (['description', 'notes'] as $words) {
            $fields[$words] = trim((string) ($fields[$words] ?? '')) ?: null;
        }

        $fields['payment_terms'] ??= null;

        // Phase E4b: with no term, it runs until it is cancelled - no renewal of its own (E4c: nor its price at one).
        if (array_key_exists('term_periods', $fields) && $fields['term_periods'] === null) {
            $fields['renewal']       = CustomerPlan::RENEWAL_AUTOMATIC;
            $fields['renewal_price'] = CustomerPlan::RENEWAL_PRICE_KEEP;
        }

        return $fields;
    }

    private function checkCode(Workspace $workspace, string $code, ?int $except = null): void
    {
        if ($this->plans->codeTaken($workspace, $code, $except)) {
            throw ValidationException::withMessages(['code' => 'Another plan has this code.']);
        }
    }

    /** Refused while an item or usage metric of $lines is inactive. */
    private function checkActive(Collection $lines): void
    {
        $item   = $lines->first(fn (CustomerPlanLine $line) => ! $line->item?->is_active);
        $metric = $lines->first(fn (CustomerPlanLine $line) => $line->usageMetric !== null && ! $line->usageMetric->is_active);

        if ($item || $metric) {
            $this->refuse(($item ? $item->item?->name : $metric->usageMetric->name).' is inactive. Make it active, or take it off the plan, first.');
        }
    }

    /**
     * The lines or add-ons to save, in order - $kind is which, and where
     * their errors go. A line kept with its item keeps its price, without
     * Manage Pricing - and its tiers, while its billing model stays tiered as
     * it was. A new one, or one given another item, needs an active item, and
     * takes its item's sales price without it. A metered line's usage metric
     * is active when put on it.
     *
     * @param  list<array<string, mixed>>  $sent
     * @param  Collection<int, CustomerPlanLine>  $saved  the plan's lines and add-ons by id
     * @return list<array<string, mixed>>
     */
    private function lines(Workspace $workspace, array $sent, string $kind, Collection $saved, bool $canPrice): array
    {
        $items   = $this->plans->itemsFor($workspace, array_map(fn (array $line) => (int) $line['item_id'], $sent));
        $metrics = $this->plans->metricsFor($workspace, array_values(array_filter(array_map(fn (array $line) => (int) ($line['usage_metric_id'] ?? 0), $sent))));
        $lines   = [];

        foreach (array_values($sent) as $index => $line) {
            $at      = "{$kind}.{$index}";
            $item    = $items[(int) $line['item_id']];
            $model   = $line['billing_model'];
            $kept    = isset($line['id']) ? $saved->get((int) $line['id']) : null;
            $same    = $kept !== null && (int) $kept->item_id === (int) $item->id;
            $metered = $model === CustomerPlan::METERED;
            $tiered  = in_array($model, CustomerPlanLine::TIERED, true);

            if (! $same && ! $item->is_active) {
                throw ValidationException::withMessages(["{$at}.item_id" => "{$item->name} is inactive."]);
            }

            $metric = $metered ? $metrics[(int) $line['usage_metric_id']] : null;

            if ($metric && ! $metric->is_active && (int) $kept?->usage_metric_id !== (int) $metric->id) {
                throw ValidationException::withMessages(["{$at}.usage_metric_id" => "{$metric->name} is inactive."]);
            }

            // Without Manage Pricing a line's tiers stay as they are: no line is made tiered, nor a tiered one otherwise.
            $wasTiered = $same && in_array($kept->billing_model, CustomerPlanLine::TIERED, true);

            if (! $canPrice && ($tiered || $wasTiered) && ! ($same && $kept->billing_model === $model)) {
                throw ValidationException::withMessages(["{$at}.billing_model" => self::TIERS_PRICED]);
            }

            $lines[] = [
                'id'                => $kept?->id,
                'is_addon'          => $kind === 'addons',
                'item_id'           => $item->id,
                'description'       => trim((string) ($line['description'] ?? '')) ?: null,
                'billing_model'     => $model,
                'charge_kind'       => $model === CustomerPlan::ONE_TIME ? (($line['charge_kind'] ?? null) ?: 'other') : null,
                'usage_metric_id'   => $metric?->id,
                'quantity'          => $metered ? '0.000' : Decimal::round(Decimal::of($line['quantity']), 3),
                'included_quantity' => $metered ? Decimal::round(Decimal::of($line['included_quantity'] ?? '0'), 3) : null,
                'unit_price'        => $tiered ? '0.00' : $this->price($line, $kept, $same, $item, $canPrice, $at),
                'tiers'             => $tiered ? ($canPrice ? $this->tiers($line['tiers'], $at) : $kept->tiers) : null,
                'discountable'      => (bool) ($line['discountable'] ?? true),
                'position'          => $index + 1,
            ];
        }

        // Phase D1: a plan bills something each period (20.5) - its one-time lines besides.
        if ($kind === 'lines' && $lines !== [] && ! array_filter($lines, fn (array $line) => $line['billing_model'] !== CustomerPlan::ONE_TIME)) {
            throw ValidationException::withMessages(['lines' => 'Add at least one line billed each period: a plan is not one-time charges alone.']);
        }

        return $lines;
    }

    /** An untiered line's price: as typed under Manage Pricing; without it, the kept line's, or its item's sales price. */
    private function price(array $line, ?CustomerPlanLine $kept, bool $same, Item $item, bool $canPrice, string $at): string
    {
        $price = match (true) {
            $canPrice => $line['unit_price'] ?? null,
            $same     => $kept->unit_price,
            default   => $item->sale_price,
        };

        if ($price === null || $price === '') {
            throw ValidationException::withMessages(["{$at}.unit_price" => $canPrice
                ? 'Enter its price.'
                : "{$item->name} has no sales price. Someone who may manage pricing has to price this line."]);
        }

        return Decimal::round(Decimal::of($price), 2);
    }

    /**
     * A tiered line's tiers as typed, as kept: in order, each but the last
     * up to more than the one before, the last for everything above, each
     * with its price per unit and a flat fee (none: 0).
     *
     * @return list<array{up_to: ?string, unit_price: string, flat_fee: string}>
     */
    private function tiers(array $sent, string $at): array
    {
        $sent  = array_values($sent);
        $last  = count($sent) - 1;
        $from  = null;
        $tiers = [];

        foreach ($sent as $index => $tier) {
            $upTo  = ($tier['up_to'] ?? '') === '' ? null : Decimal::round(Decimal::of($tier['up_to']), 3);
            $price = $tier['unit_price'] ?? '';
            $error = match (true) {
                $index === $last && $upTo !== null                         => ['up_to', 'The last tier has no limit: it takes everything above the one before.'],
                $index < $last && $upTo === null                           => ['up_to', 'Enter the quantity this tier goes up to.'],
                $upTo !== null && $from !== null && bccomp($upTo, $from, 3) <= 0 => ['up_to', 'More than the tier before goes up to ('.$this->plain($from).').'],
                $price === '' || $price === null                           => ['unit_price', 'Enter its price.'],
                default                                                    => null,
            };

            if ($error) {
                throw ValidationException::withMessages(["{$at}.tiers.{$index}.{$error[0]}" => $error[1]]);
            }

            $tiers[] = ['up_to' => $upTo, 'unit_price' => Decimal::round(Decimal::of($price), 2), 'flat_fee' => Decimal::round(Decimal::of($tier['flat_fee'] ?? '0'), 2)];
            $from    = $upTo;
        }

        return $tiers;
    }

    /** "10" for "10.000", "2.5" for "2.500". */
    private function plain(string $number): string
    {
        return str_contains($number, '.') ? rtrim(rtrim($number, '0'), '.') : $number;
    }

    /**
     * Its billing model and amount from its $lines (20.7), metered usage
     * aside - and (Phase D1) its one-time lines apart: their total is its
     * one-time amount, in neither.
     */
    private function totals(array $lines): array
    {
        $once      = fn (array $line) => $line['billing_model'] === CustomerPlan::ONE_TIME;
        $recurring = array_values(array_filter($lines, fn (array $line) => ! $once($line)));

        return [
            'billing_model'   => CustomerPlan::modelOf(array_column($recurring, 'billing_model')),
            'amount'          => Decimal::sum(array_map(fn (array $line) => $this->lineAmount($line) ?? '0', $recurring)),
            'one_time_amount' => Decimal::sum(array_map(fn (array $line) => (string) $this->lineAmount($line), array_values(array_filter($lines, $once)))),
        ];
    }

    /** What a line comes to each period at its quantity - none for metered usage, known only from its records. */
    private function lineAmount(array $line): ?string
    {
        return $line['billing_model'] === CustomerPlan::METERED
            ? null
            : $this->pricing->amount($line['billing_model'], (string) $line['quantity'], (string) $line['unit_price'], $line['tiers'] ?? []);
    }

    /** A new version when the plan's terms are not its newest version's - its number, or null for none. */
    private function nextVersion(CustomerPlan $plan, User $user): ?int
    {
        $snapshot = $this->snapshot($plan->refresh());
        $latest   = $this->plans->latestVersion($plan);

        if ($latest !== null && $this->terms($latest->snapshot) === $this->terms($snapshot)) {
            return null;
        }

        $version = $latest ? $latest->version + 1 : $plan->version;

        $this->plans->update($plan, ['version' => $version]);
        $this->plans->addVersion($plan, $version, $snapshot, $user->id);

        return $version;
    }

    /**
     * A snapshot's terms, to compare: its lines' and add-ons' names aside, as
     * an item or usage metric may be renamed, with what a version kept before
     * Phase A2 had none of as it is on a line without it - and each of its
     * objects' keys sorted, as MySQL keeps a JSON object's keys in an order of
     * its own: a version read back is not in the order it was written.
     */
    private function terms(array $snapshot): array
    {
        // Phase D1: a one-time add-on kept before had no kind - Other, as the migration made it.
        $line = fn (array $line) => Arr::except([
            ...self::LINE_DEFAULTS,
            'charge_kind' => ($line['billing_model'] ?? null) === CustomerPlan::ONE_TIME ? 'other' : null,
            ...$line,
        ], self::NAMES);

        // Phase E4b: one kept before had no term - it ran until it was cancelled.
        $snapshot           = [...self::TRIAL_DEFAULTS, 'proration' => CustomerPlan::PRORATE_NONE, 'term_periods' => null, 'renewal' => CustomerPlan::RENEWAL_AUTOMATIC, 'renewal_price' => CustomerPlan::RENEWAL_PRICE_KEEP, 'one_time_amount' => '0.00', ...$snapshot];
        $snapshot['lines']  = array_map($line, $snapshot['lines'] ?? []);
        $snapshot['addons'] = array_map($line, $snapshot['addons'] ?? []);

        return $this->keysSorted($snapshot);
    }

    /** $value with every object's keys sorted, its lists left in their order (a plan's lines keep theirs). */
    private function keysSorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(fn (mixed $item) => $this->keysSorted($item), $value);

        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    /** The plan's terms, lines and add-ons as they are now: a version's snapshot (CustomerPlanVersion). */
    private function snapshot(CustomerPlan $plan): array
    {
        $plan->load(['lines.item:id,name', 'lines.usageMetric:id,name,unit', 'addons.item:id,name', 'addons.usageMetric:id,name,unit']);

        return [
            'code'           => $plan->code,
            'name'           => $plan->name,
            'description'    => $plan->description,
            'currency'       => $plan->currency,
            'interval_count' => $plan->interval_count,
            'interval_unit'  => $plan->interval_unit,
            'timing'         => $plan->timing,
            'payment_terms'  => $plan->payment_terms,
            'notes'          => $plan->notes,
            'trial_days'     => $plan->trial_days,
            'trial_auto_convert' => $plan->trial_auto_convert,
            'trial_charges'  => $plan->trial_charges,
            'proration'      => $plan->proration,
            'term_periods'   => $plan->term_periods,
            'renewal'        => $plan->renewal,
            'renewal_price'  => $plan->renewal_price,
            'billing_model'  => $plan->billing_model,
            'amount'         => (string) $plan->amount,
            'one_time_amount' => (string) $plan->one_time_amount,
            'lines'          => $plan->lines->map(fn (CustomerPlanLine $line) => $this->snapshotLine($line))->values()->all(),
            'addons'         => $plan->addons->map(fn (CustomerPlanLine $line) => $this->snapshotLine($line))->values()->all(),
        ];
    }

    private function snapshotLine(CustomerPlanLine $line): array
    {
        $fields = [
            'billing_model' => $line->billing_model,
            'charge_kind'   => $line->charge_kind,
            'quantity'      => (string) $line->quantity,
            'unit_price'    => (string) $line->unit_price,
            'tiers'         => $line->tiers ?? [],
        ];

        return [
            'item_id'           => (int) $line->item_id,
            'item'              => $line->item?->name,
            'description'       => $line->description,
            'usage_metric_id'   => $line->usage_metric_id === null ? null : (int) $line->usage_metric_id,
            'usage_metric'      => $line->usageMetric?->name,
            'usage_unit'        => $line->usageMetric?->unit,
            'included_quantity' => $line->included_quantity === null ? null : (string) $line->included_quantity,
            'discountable'      => $line->discountable,
            ...$fields,
            'amount'            => $this->lineAmount($fields),
        ];
    }

    /** "Gold" (GOLD-M), for the Activity Log. */
    private function named(CustomerPlan $plan): string
    {
        return "\"{$plan->name}\" ({$plan->code})";
    }
}
