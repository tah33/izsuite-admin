<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\CustomerPlan;
use App\Models\User\CustomerPlanLine;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionLine;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerPlanRepository;
use App\Repositories\User\CustomerSubscriptionRepository;
use App\Repositories\User\CustomerSubscriptionSettingRepository;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\WorkspaceAccess;
use App\Services\User\Workspaces\WorkspaceSequence;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Customer subscriptions (Doc 20 sections 20.9 to 20.12 - Phase B1): made by
 * hand from an active plan for a customer, as a draft or activated at once;
 * a draft changed, activated or deleted. An active subscription is kept as
 * it was activated.
 *
 * A subscription takes the lines and add-ons of its plan's current version -
 * each per-unit or tiered one at the quantity chosen for it, the others as
 * the plan has them - in the plan's currency, interval and timing, at one of
 * the user's locations. It starts no more than 31 days back and within a
 * year; its billing anchor, where its first full period starts, is on its
 * start or within one period after it.
 *
 * Activation (20.11) checks the customer, the plan and the version the draft
 * took, the location, the start, and that its items and usage metrics are
 * active, and keeps who did it, when, from where, how the customer agreed
 * and the plan version - setting the day its first recurring invoice is due.
 */
class CustomerSubscriptionService
{
    use RefusesConflicts;

    public const ACTIVATE = 'subscriptions.subscriptions.activate';

    /** How far back a subscription may start: one agreed earlier and recorded late. */
    private const DAYS_BACK = 31;

    /** Priced at the quantity a subscription takes of it. */
    private const BY_QUANTITY = [CustomerPlan::PER_UNIT, CustomerPlan::GRADUATED, CustomerPlan::VOLUME];

    public function __construct(
        protected CustomerSubscriptionRepository $subscriptions,
        protected CustomerPlanRepository $plans,
        protected CustomerSubscriptionSettingRepository $settings,
        protected CustomerSubscriptionSchedule $schedule,
        protected CustomerPlanPricing $pricing,
        protected WorkspaceAccess $access,
        protected WorkspaceSequence $sequence,
        protected BusinessCalendar $calendar,
    ) {}

    public function list(Workspace $workspace, array $filters, int $perPage): LengthAwarePaginator
    {
        return $this->subscriptions->paginateFor($workspace, $filters, $perPage, $this->access->locations());
    }

    public function find(Workspace $workspace, int $id): CustomerSubscription
    {
        return $this->subscriptions->findFor($workspace, $id, $this->access->locations()) ?? abort(404, 'Subscription not found.');
    }

    /**
     * What a subscription is made from: the plans it may take - the active
     * ones, and $keepPlan, a draft's own - how a new one's invoices are made,
     * and the business's today.
     *
     * @return array{plans: \Illuminate\Database\Eloquent\Collection, invoice_method: string, today: string}
     */
    public function options(Workspace $workspace, ?int $keepPlan): array
    {
        return [
            'plans'          => $this->subscriptions->plansFor($workspace, $keepPlan),
            'invoice_method' => $this->settings->forWorkspace($workspace)->default_invoice_method,
            'today'          => $this->today($workspace)->toDateString(),
        ];
    }

    /**
     * Its schedule as its page shows it (20.12): the period the business's
     * today falls in - the first, before it starts - when it is first
     * invoiced and next invoiced, and the last day before its anchor while
     * those days, from its start, are not billed.
     *
     * @return array{period_start: string, period_end: string, first_invoice_date: string, next_invoice_date: string, unbilled_until: ?string}
     */
    public function schedule(Workspace $workspace, CustomerSubscription $subscription): array
    {
        $anchor = $subscription->anchor_date->toDateString();
        $start  = $subscription->start_date->toDateString();
        $first  = $this->schedule->invoiceDate($anchor, $subscription->interval_count, $subscription->interval_unit, $subscription->timing, 0)->toDateString();

        [, $from, $to] = $this->schedule->periodOn($anchor, $subscription->interval_count, $subscription->interval_unit, $this->today($workspace)->toDateString());

        return [
            'period_start'       => $from->toDateString(),
            'period_end'         => $to->toDateString(),
            'first_invoice_date' => $first,
            'next_invoice_date'  => $subscription->next_invoice_date?->toDateString() ?? $first,
            'unbilled_until'     => $anchor > $start ? CarbonImmutable::parse($anchor)->subDay()->toDateString() : null,
        ];
    }

    /** $data is validated (see SaveCustomerSubscriptionRequest): a draft, or activated at once. */
    public function create(Workspace $workspace, User $user, array $data): CustomerSubscription
    {
        $activate = ($data['status'] ?? CustomerSubscription::DRAFT) === CustomerSubscription::ACTIVE;

        if ($activate && ! $this->access->allows($user, $workspace, self::ACTIVATE)) {
            abort(403, 'A subscription is activated by someone who may activate subscriptions.');
        }

        [$fields, $lines] = $this->terms($workspace, $data);

        $subscription = DB::transaction(function () use ($workspace, $user, $data, $fields, $lines, $activate) {
            $prefix       = $this->settings->forWorkspace($workspace)->subscription_prefix;
            $subscription = $this->subscriptions->create($workspace, [
                ...$fields,
                'number'     => $prefix.sprintf('%05d', $this->sequence->next($workspace->id, CustomerSubscription::NUMBER_SEQUENCE)),
                'status'     => CustomerSubscription::DRAFT,
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ]);
            $this->subscriptions->replaceLines($subscription, $lines);

            if ($activate) {
                $this->activated($workspace, $this->subscriptions->loadShown($subscription), $user, $data['agreement'] ?? null);
            }

            return $subscription;
        });

        $subscription = $this->subscriptions->loadShown($subscription->refresh());

        ActivityLogService::record('created', "Added subscription {$this->named($subscription)}".($activate ? ', active' : ', as a draft'), $subscription, ['source' => 'api']);

        return $subscription;
    }

    /** $data is validated (see SaveCustomerSubscriptionRequest): a draft's terms, its lines made again from its plan's version. */
    public function update(Workspace $workspace, int $id, User $user, array $data): CustomerSubscription
    {
        $subscription = $this->find($workspace, $id);

        if (! $subscription->isDraft()) {
            $this->refuse("{$subscription->number} is active: it keeps the terms it was activated on.");
        }

        [$fields, $lines] = $this->terms($workspace, $data);

        DB::transaction(function () use ($subscription, $user, $fields, $lines) {
            $this->subscriptions->update($subscription, [...$fields, 'updated_by' => $user->id]);
            $this->subscriptions->replaceLines($subscription, $lines);
        });

        $subscription = $this->subscriptions->loadShown($subscription->refresh());

        ActivityLogService::record('updated', "Updated subscription {$this->named($subscription)}", $subscription, ['source' => 'api']);

        return $subscription;
    }

    /** A draft activated (20.11), the customer's agreement confirmed - $agreement is how they agreed. */
    public function activate(Workspace $workspace, int $id, User $user, ?string $agreement): CustomerSubscription
    {
        $subscription = $this->find($workspace, $id);

        DB::transaction(fn () => $this->activated($workspace, $subscription, $user, $agreement));

        $subscription = $this->subscriptions->loadShown($subscription->refresh());

        ActivityLogService::record('updated', "Activated subscription {$this->named($subscription)}, on version {$subscription->plan_version}", $subscription, ['source' => 'api']);

        return $subscription;
    }

    /** Only a draft: an active subscription is kept. */
    public function delete(Workspace $workspace, int $id): void
    {
        $subscription = $this->find($workspace, $id);

        if (! $subscription->isDraft()) {
            $this->refuse("{$subscription->number} has been activated, so it is kept.");
        }

        $this->subscriptions->delete($subscription);

        ActivityLogService::record('deleted', "Deleted subscription {$this->named($subscription)}", $subscription, ['source' => 'api']);
    }

    /**
     * Checks what activation needs (20.11), then activates $subscription with
     * its first invoice's day: refused, nothing changes.
     */
    private function activated(Workspace $workspace, CustomerSubscription $subscription, User $user, ?string $agreement): void
    {
        $plan    = $subscription->plan;
        $contact = $subscription->contact;

        $refusal = match (true) {
            ! $subscription->isDraft()                         => "{$subscription->number} is active already.",
            ! $contact->is_active                              => "{$contact->name} is inactive. Make them active, or choose another customer, first.",
            $plan->status !== CustomerPlan::ACTIVE             => "{$plan->name} is not active: only an active plan takes new subscriptions.",
            $plan->version !== $subscription->plan_version     => "{$plan->name} is now version {$plan->version}. Use it in this subscription, and save it, before activating.",
            ! $subscription->location->is_active               => "{$subscription->location->name} is inactive. Choose another location first.",
            $subscription->start_date->toDateString() < $this->earliestStart($workspace) => 'It starts more than '.self::DAYS_BACK.' days ago. Change its start first.',
            default                                            => $this->inactiveOn($subscription),
        };

        if ($refusal !== null) {
            $this->refuse($refusal);
        }

        $first = $this->schedule->invoiceDate($subscription->anchor_date->toDateString(), $subscription->interval_count, $subscription->interval_unit, $subscription->timing, 0);

        $this->subscriptions->update($subscription, [
            'status'            => CustomerSubscription::ACTIVE,
            'activated_at'      => now(),
            'activated_by'      => $user->id,
            'activation_source' => CustomerSubscription::SOURCE_MANUAL,
            'agreement'         => trim((string) $agreement) ?: null,
            'next_invoice_date' => $first->toDateString(),
            'updated_by'        => $user->id,
        ]);
    }

    /** "Cloud Seat is inactive…" for its first inactive item, then usage metric - or null. */
    private function inactiveOn(CustomerSubscription $subscription): ?string
    {
        $lines  = $subscription->lines->concat($subscription->addons);
        $item   = $lines->first(fn (CustomerSubscriptionLine $line) => ! $line->item?->is_active);
        $metric = $lines->first(fn (CustomerSubscriptionLine $line) => $line->usageMetric !== null && ! $line->usageMetric->is_active);

        return match (true) {
            $item !== null   => "{$item->item->name} is inactive. Make it active first.",
            $metric !== null => "{$metric->usageMetric->name} is inactive. Make it active first.",
            default          => null,
        };
    }

    /**
     * A subscription's fields and lines from what was sent, each checked: its
     * customer, its plan and the version the form showed, its location, its
     * start and anchor, and each line's quantity and add-on taken.
     *
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
     */
    private function terms(Workspace $workspace, array $data): array
    {
        $contact  = $this->subscriptions->contactFor($workspace, (int) $data['contact_id']);
        $plan     = $this->subscriptions->planFor($workspace, (int) $data['customer_plan_id']);
        $location = $this->subscriptions->locationFor($workspace, (int) $data['location_id']);

        $this->fail('contact_id', match (true) {
            $contact->isMerged()                => "{$contact->name} was merged into another contact. Choose that one.",
            ! $contact->isCustomer()            => "{$contact->name} is a supplier. Choose a customer.",
            ! $contact->is_active               => "{$contact->name} is inactive.",
            default                             => null,
        });
        $this->fail('customer_plan_id', $plan->status === CustomerPlan::ACTIVE ? null : "{$plan->name} is not active: only an active plan takes new subscriptions.");
        $this->fail('plan_version', (int) $data['plan_version'] === $plan->version ? null : "{$plan->name} is now version {$plan->version}. Look at its lines again.");
        $this->fail('location_id', match (true) {
            ! $this->access->usesLocation($location->id) => 'Choose one of your locations.',
            ! $location->is_active                       => "{$location->name} is inactive.",
            default                                      => null,
        });

        $snapshot = $this->plans->latestVersion($plan)?->snapshot ?? [];
        $start    = $data['start_date'];
        $anchor   = $data['anchor_date'] ?? $start;
        $count    = (int) ($snapshot['interval_count'] ?? $plan->interval_count);
        $unit     = $snapshot['interval_unit'] ?? $plan->interval_unit;
        $next     = $this->schedule->periodStart($start, $count, $unit, 1)->toDateString();

        $this->fail('start_date', match (true) {
            $start < $this->earliestStart($workspace)                              => 'Start it no earlier than '.CarbonImmutable::parse($this->earliestStart($workspace))->format('j M Y').'.',
            $start > $this->today($workspace)->addYear()->toDateString()           => 'Start it within a year from today.',
            default                                                                => null,
        });
        $this->fail('anchor_date', $anchor < $next ? null : 'Anchor it within one billing period of its start: before '.CarbonImmutable::parse($next)->format('j M Y').'.');

        $lines  = $this->lines($snapshot['lines'] ?? [], $data['lines'], false);
        $addons = $this->addons($snapshot['addons'] ?? [], $data['addons'] ?? []);

        return [[
            'contact_id'         => $contact->id,
            'customer_plan_id'   => $plan->id,
            'plan_version'       => $plan->version,
            'location_id'        => $location->id,
            'currency'           => $snapshot['currency'] ?? $plan->currency,
            'start_date'         => $start,
            'anchor_date'        => $anchor,
            'interval_count'     => $count,
            'interval_unit'      => $unit,
            'timing'             => $snapshot['timing'] ?? $plan->timing,
            'invoice_method'     => $data['invoice_method'],
            'payment_terms'      => $data['payment_terms'] ?? null,
            'customer_reference' => trim((string) ($data['customer_reference'] ?? '')) ?: null,
            'notes'              => trim((string) ($data['notes'] ?? '')) ?: null,
            'amount'             => $this->recurring([...$lines, ...$addons]),
        ], [...$lines, ...$addons]];
    }

    /**
     * The plan version's lines as the subscription takes them: one sent for
     * each, its quantity used where the line is priced by quantity.
     *
     * @param  list<array<string, mixed>>  $versionLines
     * @param  list<array<string, mixed>>  $sent
     * @return list<array<string, mixed>>
     */
    private function lines(array $versionLines, array $sent, bool $addons): array
    {
        if (count($sent) !== count($versionLines)) {
            throw ValidationException::withMessages(['lines' => 'Give each of the plan\'s lines its quantity.']);
        }

        $lines = [];

        foreach (array_values($versionLines) as $index => $line) {
            $lines[] = $this->line($line, $index, $sent[$index]['quantity'] ?? null, "lines.{$index}.quantity", $addons, count($lines) + 1);
        }

        return $lines;
    }

    /**
     * The plan version's add-ons the customer took, by their place in it,
     * each at the quantity sent where it is priced by quantity.
     *
     * @param  list<array<string, mixed>>  $versionAddons
     * @param  list<array{index: int, quantity?: string|null}>  $taken
     * @return list<array<string, mixed>>
     */
    private function addons(array $versionAddons, array $taken): array
    {
        $addons = [];

        foreach (array_values($taken) as $at => $addon) {
            $index = (int) $addon['index'];

            if (! isset($versionAddons[$index])) {
                throw ValidationException::withMessages(["addons.{$at}.index" => 'Choose one of the plan\'s add-ons.']);
            }

            $addons[] = $this->line($versionAddons[$index], $index, $addon['quantity'] ?? null, "addons.{$at}.quantity", true, $at + 1);
        }

        return $addons;
    }

    /** One line kept from its plan version's $line (a version's snapshot line), at the place $index of it. */
    private function line(array $line, int $index, mixed $quantity, string $at, bool $addon, int $position): array
    {
        $model   = $line['billing_model'];
        $metered = $model === CustomerPlan::METERED;

        if (in_array($model, self::BY_QUANTITY, true) && ($quantity === null || $quantity === '')) {
            throw ValidationException::withMessages([$at => 'Enter how many it takes.']);
        }

        $quantity = match (true) {
            $metered                                   => '0.000',
            in_array($model, self::BY_QUANTITY, true) => Decimal::round(Decimal::of((string) $quantity), 3),
            default                                    => (string) ($line['quantity'] ?? '1.000'),
        };
        $tiers = in_array($model, CustomerPlanLine::TIERED, true) ? ($line['tiers'] ?? []) : null;

        return [
            'is_addon'          => $addon,
            'plan_position'     => $index,
            'item_id'           => (int) $line['item_id'],
            'description'       => $line['description'] ?? null,
            'billing_model'     => $model,
            'usage_metric_id'   => $line['usage_metric_id'] ?? null,
            'quantity'          => $quantity,
            'included_quantity' => $metered ? (string) ($line['included_quantity'] ?? '0.000') : null,
            'unit_price'        => (string) ($line['unit_price'] ?? '0.00'),
            'tiers'             => $tiers,
            'discountable'      => (bool) ($line['discountable'] ?? true),
            'amount'            => $metered ? null : $this->pricing->amount($model, $quantity, (string) ($line['unit_price'] ?? '0'), $tiers ?? []),
            'position'          => $position,
        ];
    }

    /** What each period's recurring charges come to: metered usage and one-time add-ons aside. */
    private function recurring(array $lines): string
    {
        return Decimal::sum(array_map(
            fn (array $line) => in_array($line['billing_model'], [CustomerPlan::METERED, CustomerPlan::ONE_TIME], true) ? '0' : (string) $line['amount'],
            $lines,
        ));
    }

    /** Refused at $field with $message - none, nothing refused. */
    private function fail(string $field, ?string $message): void
    {
        if ($message !== null) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }

    private function today(Workspace $workspace): CarbonImmutable
    {
        return $this->calendar->today($workspace);
    }

    /** The earliest start a subscription may have now: "2026-11-03". */
    private function earliestStart(Workspace $workspace): string
    {
        return $this->today($workspace)->subDays(self::DAYS_BACK)->toDateString();
    }

    /** "SUB-00001 for Karim Rahman on Gold Monthly (GOLD-M)", for the Activity Log. */
    private function named(CustomerSubscription $subscription): string
    {
        return "{$subscription->number} for {$subscription->contact?->name} on {$subscription->plan?->name} ({$subscription->plan?->code})";
    }
}
