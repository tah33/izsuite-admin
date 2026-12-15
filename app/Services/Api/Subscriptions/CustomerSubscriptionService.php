<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\CustomerPlan;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionEvent;
use App\Models\User\CustomerSubscriptionLine;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\SalesDocument;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerPlanRepository;
use App\Repositories\User\CustomerSubscriptionEventRepository;
use App\Repositories\User\CustomerSubscriptionRepository;
use App\Repositories\User\CustomerSubscriptionSettingRepository;
use App\Repositories\User\SalesTeamRepository;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\WorkspaceAccess;
use App\Services\User\Workspaces\WorkspaceSequence;
use App\Support\Countries;
use App\Support\Decimal;
use App\Support\SettingChanges;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Customer subscriptions (Doc 20 sections 20.9 to 20.12 - Phases B1 and B2):
 * made by hand from an active plan for a customer, as a draft or activated at
 * once; a draft changed, activated or deleted. An active subscription keeps
 * the terms it was activated on; its details - invoices, payment terms,
 * salesperson and team, billing address, reference and notes - are changed
 * under Edit Active Subscriptions.
 *
 * A subscription takes the lines and add-ons of its plan's current version -
 * each per-unit or tiered one at the quantity chosen for it, the others as
 * the plan has them - in the plan's currency, interval and timing, at one of
 * the user's locations. It starts no more than 31 days back and within a
 * year; its billing anchor, where its first full period starts, is on its
 * start or within one period after it. Its discount - a percentage, or an
 * amount each period, off the recurring charges that take one - is given by
 * someone who may manage pricing; without it, a draft's stays as it is.
 *
 * Activation (20.11) checks the customer, the plan and the version the draft
 * took, the location, the start, and that its items and usage metrics are
 * active, and keeps who did it, when, from where, how the customer agreed
 * and the plan version - setting the day its first recurring invoice is due.
 *
 * Phase D1: a draft may have a trial (20.15) - to the day it ends, as its
 * plan version had it to start with - and is then started rather than
 * activated (CustomerSubscriptionTrials), the customer's agreement to be
 * billed after it optional; its anchor is on its trial's end or within a
 * period after it. Its plan version's one-time lines come with it (20.16).
 * Each activation is kept in its history.
 *
 * Phase D2a: its proration policy as its plan version had it (20.17), for
 * the days from its start, or its trial's end, to its anchor
 * (CustomerSubscriptionProration). Where they are invoiced on their own, its
 * first invoice is due on their first day.
 *
 * Phase E4b: its term as its plan version has it - and its renewal, as its
 * version's unless chosen otherwise on its draft (CustomerSubscriptionRenewals).
 */
class CustomerSubscriptionService
{
    use RefusesConflicts;

    public const CREATE = 'subscriptions.subscriptions.create';

    public const ACTIVATE = 'subscriptions.subscriptions.activate';

    public const EDIT = 'subscriptions.subscriptions.edit';

    /** Phase D1: a trial cancelled (20.37's Cancel Immediately). */
    public const CANCEL = 'subscriptions.subscriptions.cancel';

    /** What an active subscription's details are: changed apart from its terms. */
    private const DETAILS = ['invoice_method', 'payment_terms', 'customer_reference', 'notes', 'salesperson_id', 'sales_team_id', 'billing_address'];

    /** How far back a subscription may start: one agreed earlier and recorded late. */
    private const DAYS_BACK = 31;

    public function __construct(
        protected CustomerSubscriptionRepository $subscriptions,
        protected CustomerPlanRepository $plans,
        protected CustomerSubscriptionSettingRepository $settings,
        protected CustomerSubscriptionSchedule $schedule,
        protected CustomerPlanPricing $pricing,
        protected WorkspaceAccess $access,
        protected WorkspaceSequence $sequence,
        protected BusinessCalendar $calendar,
        protected SalesTeamRepository $teams,
        protected CustomerSubscriptionEventRepository $events,
        protected CustomerSubscriptionTrials $trials,
        protected CustomerSubscriptionProration $proration,
        protected CustomerSubscriptionLineMaker $lineMaker,
        protected CustomerSubscriptionChangeQuote $changeQuote,
        protected CustomerSubscriptionPeriods $reckon,
        protected CustomerSubscriptionPauseAdjustment $adjustment,
        protected CustomerSubscriptionRenewals $renewals,
        protected CustomerSubscriptionSources $sources,
        protected CustomerSubscriptionOpportunities $opportunities,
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
     * the business's today, and (Phase B2) who may be named its salesperson
     * and the sales teams switched on. Phase I2a: opened from customer
     * $contactId's page, them - if a subscription may be theirs. Phase I2b:
     * opened from quotation or sales order $documentId's, what it carries to a
     * new one (CustomerSubscriptionSources::prefill()). Phase I3: opened from
     * won opportunity $opportunityId's, what it carries, as $user sees it
     * (CustomerSubscriptionOpportunities::prefill()).
     *
     * @return array{plans: \Illuminate\Database\Eloquent\Collection, invoice_method: string, today: string, people: \Illuminate\Support\Collection, teams: \Illuminate\Database\Eloquent\Collection, customer: ?array{id: int, name: string}, source: ?array, opportunity: ?array}
     */
    public function options(Workspace $workspace, ?int $keepPlan, ?int $contactId = null, ?int $documentId = null, ?User $user = null, ?int $opportunityId = null): array
    {
        $contact = $contactId === null ? null : $this->subscriptions->contactFor($workspace, $contactId);

        return [
            'plans'          => $this->subscriptions->plansFor($workspace, $keepPlan),
            'invoice_method' => $this->settings->forWorkspace($workspace)->default_invoice_method,
            'today'          => $this->today($workspace)->toDateString(),
            'people'         => $this->teams->salespeople($workspace),
            'teams'          => $this->teams->forWorkspace($workspace, activeOnly: true),
            'customer'       => $this->sources->customer($contact),
            'source'         => $documentId === null ? null : $this->sources->prefill($workspace, $documentId),
            'opportunity'    => $opportunityId === null || $user === null ? null : $this->opportunities->prefill($workspace, $user, $opportunityId),
        ];
    }

    /**
     * Its schedule as its page shows it (20.12): the period the business's
     * today falls in - the first, before it starts - when it is first
     * invoiced and next invoiced, and the last day before its anchor while
     * those days, from its start - or its trial's end - are not billed.
     * Phase D2a: billed, those days prorated instead (partial) - when, and
     * what they come to before tax.
     *
     * Phase E2b: re-anchored by a pause that extended its term - the day its
     * periods are worked out from since, and its period's days paused.
     *
     * @return array{period_start: string, period_end: string, period_paused_days: ?int, anchor_on: string, first_invoice_date: string, next_invoice_date: string, unbilled_from: ?string, unbilled_until: ?string, partial: ?array, next_renewal: ?string, next_held: bool}
     */
    public function schedule(Workspace $workspace, CustomerSubscription $subscription): array
    {
        $anchor  = $subscription->anchor_date->toDateString();
        $start   = $subscription->trial_end_date?->toDateString() ?? $subscription->start_date->toDateString();
        $first   = $this->proration->firstBillOn($subscription);
        $partial = $this->proration->shown($subscription);
        $free    = $anchor > $start && $partial === null;

        // Phase E2b: as a pause that extended its term re-anchored it.
        [, $from, $to, $own] = $this->schedule->periodAt($subscription, $this->today($workspace)->toDateString());

        return [
            'period_start'       => $from->toDateString(),
            'period_end'         => $to->toDateString(),
            // Phase E2b: the days of its period paused, its term extended by them - and the day its periods are worked out from.
            'period_paused_days' => ((int) $from->diffInDays($to) + 1 - $own) ?: null,
            // Phase E3b: or by a plan change billed otherwise.
            'anchor_on'          => $this->schedule->anchorOn($subscription),
            'first_invoice_date' => $first,
            'next_invoice_date'  => $subscription->next_invoice_date?->toDateString() ?? $first,
            'unbilled_from'      => $free ? $start : null,
            'unbilled_until'     => $free ? CarbonImmutable::parse($anchor)->subDay()->toDateString() : null,
            'partial'            => $partial,
            // Phase D2b: the first day of its next billing period - a change made for it waits till then.
            'next_renewal'       => $this->changeQuote->nextRenewal($subscription, $this->today($workspace)->toDateString()),
            // Phase E2a: paused, its billing stopped, and its next period begins while it is paused - not billed: no invoice till it resumes.
            'next_held'          => $this->heldByPause($subscription),
            // Phase E2c: the rest of a period charged as it resumed from a pause, waiting for its next invoice.
            'resume_charge'      => $this->adjustment->waiting($subscription),
            // Phase E4b: its current term, and its renewal - none: it runs until it is cancelled.
            'term'               => $this->renewals->shown($workspace, $subscription),
        ];
    }

    /**
     * Phase E2a: whether its next period begins inside the pause it is in,
     * its billing stopped - and so is never billed; (E2b) or waits for it to
     * resume, its term extended.
     */
    private function heldByPause(CustomerSubscription $subscription): bool
    {
        $pause = $subscription->status === CustomerSubscription::PAUSED ? $subscription->pause : null;

        if ($pause === null || $subscription->next_invoice_date === null) {
            return false;
        }

        $next = $this->reckon->next($subscription);

        return $pause->extendsTerm() ? $this->reckon->heldFor($subscription, $next) : $pause->stopsBilling() && $next['starts_on'] >= $pause->paused_on->toDateString();
    }

    /** $data is validated (see SaveCustomerSubscriptionRequest): a draft, or activated at once. */
    public function create(Workspace $workspace, User $user, array $data): CustomerSubscription
    {
        $activate = ($data['status'] ?? CustomerSubscription::DRAFT) === CustomerSubscription::ACTIVE;

        if ($activate && ! $this->access->allows($user, $workspace, self::ACTIVATE)) {
            abort(403, 'A subscription is activated by someone who may activate subscriptions.');
        }

        [$fields, $lines] = $this->terms($workspace, $user, $data, null);

        // Phase I2b: made from a quotation or sales order - its customer's, as it allows.
        $source = empty($data['source_document_id']) ? null : $this->sources->check($workspace, (int) $data['source_document_id'], (int) $data['contact_id']);

        // Phase I3: made from a won opportunity - its contact's - or from a document made from one, which keeps it.
        $opportunity = empty($data['opportunity_id']) ? null : $this->opportunities->check($workspace, $user, (int) $data['opportunity_id'], (int) $data['contact_id']);

        $setup        = null;
        $subscription = DB::transaction(function () use ($workspace, $user, $data, $fields, $lines, $activate, $source, $opportunity, &$setup) {
            $prefix       = $this->settings->forWorkspace($workspace)->subscription_prefix;
            $subscription = $this->subscriptions->create($workspace, [
                ...$fields,
                'number'             => $prefix.sprintf('%05d', $this->sequence->next($workspace->id, CustomerSubscription::NUMBER_SEQUENCE)),
                'status'             => CustomerSubscription::DRAFT,
                'source_document_id' => $source?->id,
                'opportunity_id'     => $opportunity?->id ?? $source?->opportunity_id,
                'created_by'         => $user->id,
                'updated_by'         => $user->id,
            ]);
            $this->subscriptions->replaceLines($subscription, $lines);

            if ($source !== null) {
                $this->sources->made($source, $user);
            }

            if ($activate) {
                $setup = $this->activated($workspace, $this->subscriptions->loadShown($subscription), $user, (bool) ($data['agreed'] ?? false), $data['agreement'] ?? null);
            }

            return $subscription;
        });

        $subscription = $this->subscriptions->loadShown($subscription->refresh());

        ActivityLogService::record('created', "Added subscription {$this->named($subscription)}".match ($subscription->status) {
            CustomerSubscription::ACTIVE   => ', active',
            CustomerSubscription::TRIALING => ", in its trial to {$this->dayOf($workspace, $subscription->trial_end_date->toDateString())}",
            default                        => ', as a draft',
        }.match (true) {
            $source !== null      => ', from '.$this->sources->describe($source),
            $opportunity !== null => ', from '.$this->opportunities->describe($opportunity),
            default               => '',
        }, $subscription, ['source' => 'api']);
        $this->trials->started($workspace, $setup);

        return $subscription;
    }

    /** $data is validated (see SaveCustomerSubscriptionRequest): a draft's terms, its lines made again from its plan's version. */
    public function update(Workspace $workspace, int $id, User $user, array $data): CustomerSubscription
    {
        $subscription = $this->find($workspace, $id);

        if (! $subscription->isDraft()) {
            $this->refuse(match (true) {
                $subscription->isTrialing() => "{$subscription->number} is in its trial: it keeps the terms it was started on.",
                $subscription->hasEnded()   => "{$subscription->number} has ended: it is kept as it was.",
                default                     => "{$subscription->number} is active: it keeps the terms it was activated on.",
            });
        }

        [$fields, $lines] = $this->terms($workspace, $user, $data, $subscription);

        DB::transaction(function () use ($subscription, $user, $fields, $lines) {
            $this->subscriptions->update($subscription, [...$fields, 'updated_by' => $user->id]);
            $this->subscriptions->replaceLines($subscription, $lines);
        });

        $subscription = $this->subscriptions->loadShown($subscription->refresh());
        $changes      = $this->changes($subscription);

        ActivityLogService::record('updated', "Updated subscription {$this->named($subscription)}", $subscription, ['source' => 'api', ...($changes ? ['changes' => $changes] : [])]);

        return $subscription;
    }

    /**
     * An active subscription's details (Phase B2), under Edit Active
     * Subscriptions: how its invoices are made, its payment terms, salesperson
     * and team, billing address, reference and notes - its terms as they
     * were activated. Logged with what changed. $data is validated (see
     * UpdateCustomerSubscriptionDetailsRequest). Phase D1: one in its trial
     * too, not one that has ended.
     */
    public function updateDetails(Workspace $workspace, int $id, User $user, array $data): CustomerSubscription
    {
        $subscription = $this->find($workspace, $id);

        if ($subscription->hasEnded()) {
            $this->refuse("{$subscription->number} has ended: it is kept as it was.");
        }

        if ($subscription->isDraft()) {
            $this->refuse("{$subscription->number} is a draft: change it in its form.");
        }

        $this->subscriptions->update($subscription, [...$this->details($data, $subscription), 'updated_by' => $user->id]);

        $changes = $this->changes($subscription);

        // A save that changes nothing is worth no entry - nor LogApiWriteActivity's generic one.
        $changes !== []
            ? ActivityLogService::record('updated', "Updated the details of subscription {$this->named($subscription)}", $subscription, ['source' => 'api', 'changes' => $changes])
            : ActivityLogService::skipForThisRequest();

        return $this->subscriptions->loadShown($subscription->refresh());
    }

    /**
     * Whether $user may add or remove $subscription's attachments: a draft's
     * under Create Subscriptions, an active one's under Edit Active
     * Subscriptions.
     */
    public function authorizeFiles(Workspace $workspace, User $user, CustomerSubscription $subscription): void
    {
        if (! $this->access->allows($user, $workspace, $subscription->isDraft() ? self::CREATE : self::EDIT)) {
            abort(403, $subscription->isDraft() ? 'A draft\'s files are changed by someone who may create subscriptions.' : 'An active subscription\'s files are changed by someone who may edit active subscriptions.');
        }
    }

    /** "subscription SUB-00001", for its files' Activity Log entries. */
    public function describe(CustomerSubscription $subscription): string
    {
        return "subscription {$subscription->number}";
    }

    /**
     * A draft activated (20.11), the customer's agreement confirmed -
     * $agreement is how they agreed - or (Phase D1) with a trial, its trial
     * started: the customer's agreement to be billed after it optional.
     */
    public function activate(Workspace $workspace, int $id, User $user, bool $agreed, ?string $agreement): CustomerSubscription
    {
        $subscription = $this->find($workspace, $id);
        $setup        = DB::transaction(fn () => $this->activated($workspace, $subscription, $user, $agreed, $agreement));
        $subscription = $this->subscriptions->loadShown($subscription->refresh());

        ActivityLogService::record('updated', $subscription->isTrialing()
            ? "Started the trial of subscription {$this->named($subscription)}, on version {$subscription->plan_version}, to {$this->dayOf($workspace, $subscription->trial_end_date->toDateString())}"
            : "Activated subscription {$this->named($subscription)}, on version {$subscription->plan_version}", $subscription, ['source' => 'api']);
        $this->trials->started($workspace, $setup);

        return $subscription;
    }

    /** Phase D1: a subscription in its trial made active now (CustomerSubscriptionTrials::convert()). */
    public function convert(Workspace $workspace, int $id, User $user, ?string $agreement): CustomerSubscription
    {
        return $this->trials->convert($workspace, $id, $user, $agreement);
    }

    /** Phase D1: a trial cancelled, under Cancel Immediately (CustomerSubscriptionTrials::cancel()). */
    public function cancelTrial(Workspace $workspace, int $id, User $user, string $reason): CustomerSubscription
    {
        return $this->trials->cancel($workspace, $id, $user, $reason);
    }

    /** Only a draft: an active subscription is kept. */
    public function delete(Workspace $workspace, int $id): void
    {
        $subscription = $this->find($workspace, $id);

        if (! $subscription->isDraft()) {
            $this->refuse("{$subscription->number} has been ".($subscription->activated_at ? 'activated' : 'started').", so it is kept.");
        }

        $this->subscriptions->delete($subscription);

        ActivityLogService::record('deleted', "Deleted subscription {$this->named($subscription)}", $subscription, ['source' => 'api']);
    }

    /**
     * Checks what activation needs (20.11), then activates $subscription with
     * its first invoice's day - or starts its trial, returning its one-time
     * charges' row where they are invoiced now: refused, nothing changes.
     */
    private function activated(Workspace $workspace, CustomerSubscription $subscription, User $user, bool $agreed, ?string $agreement): ?CustomerSubscriptionPeriod
    {
        $plan    = $subscription->plan;
        $contact = $subscription->contact;

        $refusal = match (true) {
            ! $subscription->isDraft()                         => "{$subscription->number} is ".($subscription->isTrialing() ? 'in its trial' : $subscription->status).' already.',
            ! $contact->is_active                              => "{$contact->name} is inactive. Make them active, or choose another customer, first.",
            $plan->status !== CustomerPlan::ACTIVE             => "{$plan->name} is not active: only an active plan takes new subscriptions.",
            $plan->version !== $subscription->plan_version     => "{$plan->name} is now version {$plan->version}. Use it in this subscription, and save it, before activating.",
            ! $subscription->location->is_active               => "{$subscription->location->name} is inactive. Choose another location first.",
            $subscription->start_date->toDateString() < $this->earliestStart($workspace) => 'It starts more than '.self::DAYS_BACK.' days ago. Change its start first.',
            $subscription->trial_end_date !== null && $subscription->trial_end_date->toDateString() <= $this->today($workspace)->toDateString()
                                                               => 'Its trial would have ended on '.$this->dayOf($workspace, $subscription->trial_end_date->toDateString()).'. Change its trial\'s end, or take its trial off, first.',
            default                                            => $this->inactiveOn($subscription),
        };

        if ($refusal !== null) {
            $this->refuse($refusal);
        }

        if ($subscription->trial_end_date !== null) {
            return $this->trials->start($workspace, $subscription, $user, $agreed, $agreement);
        }

        $this->fail('agreed', $agreed ? null : 'Confirm the customer has agreed to it.');

        $this->subscriptions->update($subscription, [
            'status'            => CustomerSubscription::ACTIVE,
            'activated_at'      => now(),
            'activated_by'      => $user->id,
            'activation_source' => CustomerSubscription::SOURCE_MANUAL,
            'agreement'         => trim((string) $agreement) ?: null,
            'agreed_at'         => now(),
            'next_invoice_date' => $this->proration->firstBillOn($subscription),
            'updated_by'        => $user->id,
        ]);
        $this->events->record($subscription, CustomerSubscriptionEvent::ACTIVATED, CustomerSubscription::DRAFT, $this->today($workspace)->toDateString(),
            $subscription->start_date->toDateString() === $this->today($workspace)->toDateString() ? null : 'Starting on '.$this->dayOf($workspace, $subscription->start_date->toDateString()).'.', $user);

        return null;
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
    private function terms(Workspace $workspace, User $user, array $data, ?CustomerSubscription $kept): array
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
        $trialEnd = $data['trial_end_date'] ?? null;
        $billFrom = $trialEnd ?? $start;
        $anchor   = $data['anchor_date'] ?? $billFrom;
        $count    = (int) ($snapshot['interval_count'] ?? $plan->interval_count);
        $unit     = $snapshot['interval_unit'] ?? $plan->interval_unit;
        $next     = $this->schedule->periodStart($billFrom, $count, $unit, 1)->toDateString();
        $longest  = CarbonImmutable::parse($start)->addDays(CustomerPlan::MAX_TRIAL_DAYS)->toDateString();

        $this->fail('start_date', match (true) {
            $start < $this->earliestStart($workspace)                              => 'Start it no earlier than '.CarbonImmutable::parse($this->earliestStart($workspace))->format('j M Y').'.',
            $start > $this->today($workspace)->addYear()->toDateString()           => 'Start it within a year from today.',
            default                                                                => null,
        });
        // Phase D1: a trial to the day it ends - a year at most - and billing from it.
        $this->fail('trial_end_date', $trialEnd !== null && $trialEnd > $longest ? 'A trial is '.CustomerPlan::MAX_TRIAL_DAYS.' days at most: end it by '.CarbonImmutable::parse($longest)->format('j M Y').'.' : null);
        $this->fail('anchor_date', match (true) {
            $anchor < $billFrom => 'Anchor it on its trial\'s end or after it.',
            $anchor >= $next    => 'Anchor it within one billing period of its '.($trialEnd ? 'trial\'s end' : 'start').': before '.CarbonImmutable::parse($next)->format('j M Y').'.',
            default             => null,
        });

        $lines    = [...$this->lines($snapshot['lines'] ?? [], $data['lines']), ...$this->addons($snapshot['addons'] ?? [], $data['addons'] ?? [])];
        $currency = $snapshot['currency'] ?? $plan->currency;

        // Its discount is given under Manage Pricing; without it, a draft's stays as it is - a new one has none.
        [$type, $value] = $this->access->allows($user, $workspace, CustomerPlanService::PRICING)
            ? [$data['discount_type'] ?? null, $data['discount_value'] ?? null]
            : [$kept?->discount_type, $kept?->discount_value];
        $gross    = $this->recurring($lines);
        $discount = $this->discount($lines, $type, $type === null ? null : (string) $value, $currency);

        return [[
            'contact_id'       => $contact->id,
            'customer_plan_id' => $plan->id,
            'plan_version'     => $plan->version,
            'location_id'      => $location->id,
            'currency'         => $currency,
            'start_date'       => $start,
            'anchor_date'      => $anchor,
            'trial_end_date'   => $trialEnd,
            'trial_auto_convert' => (bool) ($snapshot['trial_auto_convert'] ?? true),
            'trial_charges'    => $snapshot['trial_charges'] ?? CustomerPlan::TRIAL_CHARGES_AFTER,
            // Phase D2a: a version kept before had none - no proration, as it billed.
            'proration'        => $snapshot['proration'] ?? CustomerPlan::PRORATE_NONE,
            // Phase E4b: its version's term - none kept before: none - and its renewal, as chosen.
            'term_periods'     => $snapshot['term_periods'] ?? null,
            'renewal'          => isset($snapshot['term_periods']) ? ($data['renewal'] ?? $snapshot['renewal'] ?? CustomerPlan::RENEWAL_AUTOMATIC) : CustomerPlan::RENEWAL_AUTOMATIC,
            'renewal_price'    => isset($snapshot['term_periods']) ? ($data['renewal_price'] ?? $snapshot['renewal_price'] ?? CustomerPlan::RENEWAL_PRICE_KEEP) : CustomerPlan::RENEWAL_PRICE_KEEP,
            'interval_count'   => $count,
            'interval_unit'    => $unit,
            'timing'           => $snapshot['timing'] ?? $plan->timing,
            ...$this->details($data, $kept),
            'discount_type'    => $type,
            'discount_value'   => $type === null ? null : Decimal::round(Decimal::of((string) $value), 2),
            'discount_amount'  => $discount,
            'amount'           => bcsub($gross, $discount, 2),
        ], $lines];
    }

    /**
     * Its details as sent, trimmed: empty words as none, an address with
     * nothing in it as none (its customer's). An address the same as $kept's,
     * whatever the order of its parts, is left as it is: MySQL reads a JSON
     * column back with its keys in an order of its own, and the same address
     * in another order would be saved - and logged - as changed.
     */
    private function details(array $data, ?CustomerSubscription $kept): array
    {
        $details = [...array_fill_keys(self::DETAILS, null), ...Arr::only($data, self::DETAILS)];

        foreach (['customer_reference', 'notes'] as $words) {
            $details[$words] = trim((string) ($details[$words] ?? '')) ?: null;
        }

        $parts                      = array_filter(Arr::only((array) $details['billing_address'], SalesDocument::ADDRESS_PARTS), fn ($part) => filled($part));
        $details['billing_address'] = $parts ? [...array_fill_keys(SalesDocument::ADDRESS_PARTS, null), ...array_map(fn ($part) => trim((string) $part), $parts)] : null;

        if ($kept !== null && $this->sortedAddress($kept->billing_address) === $this->sortedAddress($details['billing_address'])) {
            unset($details['billing_address']);
        }

        return $details;
    }

    /**
     * What its last save changed, for the Activity Log (SettingChanges), its
     * billing address in words - as an online order's is - rather than its
     * parts as the database keeps them.
     */
    private function changes(CustomerSubscription $subscription): array
    {
        $before = $subscription->newInstance()->setRawAttributes($subscription->getPrevious())->billing_address;

        return array_map(fn (array $change) => $change['setting'] === 'billing_address'
            ? [...$change, 'from' => $this->addressWords($before), 'to' => $this->addressWords($subscription->billing_address)]
            : $change, SettingChanges::of($subscription));
    }

    /** "Level 4, Gulshan Avenue, Dhaka, Bangladesh": an address's parts in order, its country by name - none, none. */
    private function addressWords(?array $address): ?string
    {
        if ($address === null) {
            return null;
        }

        $parts = array_map(fn (string $part) => $part === 'country' ? Countries::name($address[$part] ?? null) : ($address[$part] ?? null), SalesDocument::ADDRESS_PARTS);

        return implode(', ', array_filter($parts, fn ($part) => filled($part)));
    }

    /** $address with its parts in one order, to compare - none, none. */
    private function sortedAddress(?array $address): ?array
    {
        if ($address !== null) {
            ksort($address);
        }

        return $address;
    }

    /**
     * What its discount takes off each period: a percentage of, or an amount
     * off, its recurring charges that take a discount - none, nothing. Refused
     * when nothing on it takes one, or the amount is more than they come to.
     */
    private function discount(array $lines, ?string $type, ?string $value, string $currency): string
    {
        if ($type === null) {
            return '0.00';
        }

        $base = $this->lineMaker->discountBase($lines);

        $this->fail('discount_value', match (true) {
            bccomp($base, '0', 2) <= 0                                         => 'Nothing on it takes a discount.',
            $type === CustomerSubscription::AMOUNT && bccomp($value, $base, 2) > 0 => "More than what takes a discount comes to ({$currency} {$base}).",
            default                                                            => null,
        });

        return $type === CustomerSubscription::PERCENT
            ? Decimal::round(bcdiv(bcmul($base, $value, 6), '100', 6), 2)
            : Decimal::round(Decimal::of($value), 2);
    }

    /**
     * The plan version's lines as the subscription takes them: one sent for
     * each, its quantity used where the line is priced by quantity.
     *
     * @param  list<array<string, mixed>>  $versionLines
     * @param  list<array<string, mixed>>  $sent
     * @return list<array<string, mixed>>
     */
    private function lines(array $versionLines, array $sent): array
    {
        return $this->lineMaker->linesOf($versionLines, $sent);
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
        return $this->lineMaker->addonsOf($versionAddons, $taken);
    }

    /** What each period's recurring charges come to: metered usage and one-time add-ons aside. */
    private function recurring(array $lines): string
    {
        return $this->lineMaker->recurring($lines);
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

    /** "18 Dec 2026", in the business's own date format. */
    private function dayOf(Workspace $workspace, string $day): string
    {
        return date($workspace->date_format ?: 'd M Y', strtotime($day));
    }

    /** "SUB-00001 for Karim Rahman on Gold Monthly (GOLD-M)", for the Activity Log. */
    private function named(CustomerSubscription $subscription): string
    {
        return "{$subscription->number} for {$subscription->contact?->name} on {$subscription->plan?->name} ({$subscription->plan?->code})";
    }
}
