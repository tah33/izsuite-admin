<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\CustomerPlan;
use App\Models\User\CustomerPlanVersion;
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
 * Subscription plans (Doc 20 sections 20.5 to 20.8 - Phase A1): made, as a
 * draft or active; changed while not archived; made active, inactive,
 * archived and restored; deleted only while never active.
 *
 * A plan's code is unique in the business, in capitals. Its billing model
 * follows from its lines, and its amount is what one period comes to, its
 * lines at their starting quantities. A new line needs an active item.
 *
 * Prices are set by a member who may Manage Pricing. Without it, a member
 * who may Manage Plans makes and changes plans with their items' sales
 * prices: a line they add takes its item's, the prices a plan has stay, and
 * a plan of theirs is in the base currency.
 *
 * Once a plan has been active it is versioned (20.5): its first version is
 * kept as it is first made active, and each change after that alters its
 * terms makes the next - so a subscription keeps the version it was
 * activated on (Phase B). Its currency stays, and it is archived, never
 * deleted.
 */
class CustomerPlanService
{
    use RefusesConflicts;

    public const PRICING = 'subscriptions.plans.pricing';

    private const FIELDS = ['code', 'name', 'description', 'currency', 'interval_count', 'interval_unit', 'timing', 'payment_terms', 'notes'];

    /** Where each status may go: from => [to => what it is called]. */
    private const MOVES = [
        CustomerPlan::DRAFT    => [CustomerPlan::ACTIVE => 'activated'],
        CustomerPlan::ACTIVE   => [CustomerPlan::INACTIVE => 'made inactive', CustomerPlan::ARCHIVED => 'archived'],
        CustomerPlan::INACTIVE => [CustomerPlan::ACTIVE => 'activated', CustomerPlan::ARCHIVED => 'archived'],
        CustomerPlan::ARCHIVED => [CustomerPlan::INACTIVE => 'restored as inactive'],
    ];

    public function __construct(
        protected CustomerPlanRepository $plans,
        protected CustomerSubscriptionSettingRepository $settings,
        protected WorkspaceAccess $access,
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
        ];
    }

    /** $data is validated (see SaveCustomerPlanRequest): a draft, or an active plan at once. */
    public function create(Workspace $workspace, User $user, array $data): CustomerPlan
    {
        $canPrice = $this->access->allows($user, $workspace, self::PRICING);
        $fields   = $this->fields($data);

        $this->checkCode($workspace, $fields['code']);

        if (! $canPrice && $fields['currency'] !== $workspace->base_currency) {
            throw ValidationException::withMessages(['currency' => 'A plan in another currency is priced by someone who may manage pricing.']);
        }

        $lines  = $this->lines($workspace, $data['lines'], collect(), $canPrice);
        $active = ($data['status'] ?? CustomerPlan::DRAFT) === CustomerPlan::ACTIVE;

        $plan = DB::transaction(function () use ($workspace, $user, $fields, $lines, $active) {
            $plan = $this->plans->create($workspace, [
                ...$fields, ...$this->totals($lines),
                'status'       => $active ? CustomerPlan::ACTIVE : CustomerPlan::DRAFT,
                'activated_at' => $active ? now() : null,
                'created_by'   => $user->id,
                'updated_by'   => $user->id,
            ]);
            $this->plans->replaceLines($plan, $lines);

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

        $lines   = $this->lines($workspace, $data['lines'], $this->plans->linesOf($plan), $canPrice);
        $version = null;

        DB::transaction(function () use ($plan, $user, $fields, $lines, &$version) {
            $this->plans->update($plan, [...$fields, ...$this->totals($lines), 'updated_by' => $user->id]);
            $this->plans->replaceLines($plan, $lines);

            if ($plan->hasBeenActive()) {
                $version = $this->nextVersion($plan, $user);
            }
        });

        ActivityLogService::record('updated', "Updated plan {$this->named($plan)}".($version ? ", now version {$version}" : ''), $plan, ['source' => 'api']);

        return [$this->plans->loadShown($plan->refresh()), $version];
    }

    /**
     * Made active (a new line's items active), inactive, archived or restored
     * (as inactive) - each only from where it may (MOVES). First made active,
     * a plan's first version is kept. Making it inactive or archiving it
     * cancels no subscription (20.5).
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
            $inactive = $plan->lines->first(fn ($line) => ! $line->item?->is_active);

            if ($inactive) {
                $this->refuse("{$inactive->item?->name} is inactive. Make it active, or take it off the plan, first.");
            }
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

    /** One of its versions, with its terms and lines as they were. */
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

        return $fields;
    }

    private function checkCode(Workspace $workspace, string $code, ?int $except = null): void
    {
        if ($this->plans->codeTaken($workspace, $code, $except)) {
            throw ValidationException::withMessages(['code' => 'Another plan has this code.']);
        }
    }

    /**
     * The lines to save, in order: a line kept with its item keeps its price
     * without Manage Pricing; a new one - or one given another item - needs
     * an active item, and takes its item's sales price without it.
     *
     * @param  list<array<string, mixed>>  $sent
     * @param  Collection<int, \App\Models\User\CustomerPlanLine>  $saved  the plan's lines by id
     * @return list<array<string, mixed>>
     */
    private function lines(Workspace $workspace, array $sent, Collection $saved, bool $canPrice): array
    {
        $items = $this->plans->itemsFor($workspace, array_map(fn (array $line) => (int) $line['item_id'], $sent));
        $lines = [];

        foreach (array_values($sent) as $index => $line) {
            $item = $items[(int) $line['item_id']];
            $kept = isset($line['id']) ? $saved->get((int) $line['id']) : null;
            $same = $kept !== null && (int) $kept->item_id === (int) $item->id;

            if (! $same && ! $item->is_active) {
                throw ValidationException::withMessages(["lines.{$index}.item_id" => "{$item->name} is inactive."]);
            }

            $price = match (true) {
                $canPrice => $line['unit_price'] ?? null,
                $same     => $kept->unit_price,
                default   => $item->sale_price,
            };

            if ($price === null || $price === '') {
                throw ValidationException::withMessages(["lines.{$index}.unit_price" => $canPrice
                    ? 'Enter its price.'
                    : "{$item->name} has no sales price. Someone who may manage pricing has to price this line."]);
            }

            $lines[] = [
                'id'            => $kept?->id,
                'item_id'       => $item->id,
                'description'   => trim((string) ($line['description'] ?? '')) ?: null,
                'billing_model' => $line['billing_model'],
                'quantity'      => Decimal::round(Decimal::of($line['quantity']), 3),
                'unit_price'    => Decimal::round(Decimal::of($price), 2),
                'position'      => $index + 1,
            ];
        }

        return $lines;
    }

    /** Its billing model and amount from $lines (20.7). */
    private function totals(array $lines): array
    {
        return [
            'billing_model' => CustomerPlan::modelOf(array_column($lines, 'billing_model')),
            'amount'        => Decimal::sum(array_map(fn (array $line) => $this->lineAmount($line['quantity'], $line['unit_price']), $lines)),
        ];
    }

    private function lineAmount(string $quantity, string $unitPrice): string
    {
        return Decimal::round(bcmul($quantity, $unitPrice, 6), 2);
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
     * A snapshot's terms, to compare: its lines' item names aside, as an item may be renamed - and each of its objects'
     * keys sorted, as MySQL keeps a JSON object's keys in an order of its own: a version read back is not in the order
     * it was written.
     */
    private function terms(array $snapshot): array
    {
        $snapshot['lines'] = array_map(fn (array $line) => Arr::except($line, 'item'), $snapshot['lines'] ?? []);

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

    /** The plan's terms and lines as they are now: a version's snapshot (CustomerPlanVersion). */
    private function snapshot(CustomerPlan $plan): array
    {
        $plan->load('lines.item:id,name');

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
            'billing_model'  => $plan->billing_model,
            'amount'         => (string) $plan->amount,
            'lines'          => $plan->lines->map(fn ($line) => [
                'item_id'       => (int) $line->item_id,
                'item'          => $line->item?->name,
                'description'   => $line->description,
                'billing_model' => $line->billing_model,
                'quantity'      => (string) $line->quantity,
                'unit_price'    => (string) $line->unit_price,
                'amount'        => $this->lineAmount((string) $line->quantity, (string) $line->unit_price),
            ])->values()->all(),
        ];
    }

    /** "Gold" (GOLD-M), for the Activity Log. */
    private function named(CustomerPlan $plan): string
    {
        return "\"{$plan->name}\" ({$plan->code})";
    }
}
