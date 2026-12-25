<?php

namespace App\Services\Billing;

use App\Models\Billing\Package;
use App\Models\Billing\SubscriptionInvoice;
use App\Models\Billing\WorkspaceSubscription;
use App\Models\User\Workspace;
use App\Repositories\Billing\SubscriptionInvoiceRepository;
use App\Repositories\Billing\WorkspaceSubscriptionRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Services\User\Workspaces\PackageChangeImpact;
use Carbon\CarbonImmutable;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Changing an active subscription's plan (Doc 13 section 13 - Phase C2b):
 *
 * - up - a higher plan, or monthly to yearly - at once, its price shown
 *   first less a credit for the unused part of the paid period, worked out
 *   from what that period was paid, by the day. Its invoice issued, the plan
 *   changes when izSuite confirms the payment, for a full period from that
 *   day (SubscriptionBilling::confirm); unpaid, it lapses as the period
 *   ends. From a yearly plan an upgrade stays yearly, so no month is lost;
 * - down - a lower paid plan, or yearly to monthly - at the end of the paid
 *   period: its renewal is for the new plan and cycle, and the business
 *   moves to it then (SubscriptionCycle, Phase B2's move down). Undone until
 *   then. It and a cancellation replace each other. Shown first, the apps it
 *   turns off then, with what each stops doing; one that stops work going on
 *   - Customer Subscriptions' active schedules - is moved to only once that
 *   has been reviewed (Doc 20 section 20.38 - Phase J5b).
 *
 * To Billing Starter is cancelling (SubscriptionService::cancel).
 */
class SubscriptionChanges
{
    public const UP   = 'upgrade';

    public const DOWN = 'downgrade';

    public function __construct(
        private SubscriptionBilling $billing,
        private SubscriptionCycle $cycle,
        private WorkspaceSubscriptionRepository $subscriptions,
        private SubscriptionInvoiceRepository $invoices,
        private BusinessCalendar $calendar,
        private PackagePricing $pricing,
        private PlanAvailability $availability,
        private PackageChangeImpact $impact,
        private SubscriptionNotices $notices,
    ) {}

    /**
     * What moving to $to, $cycle, would cost and when it would happen - the
     * tax on it as it would be today (Phase D1).
     *
     * @return array{kind: string, package: Package, cycle: string, currency: string, amount: string, credit: string, tax: array{name: ?string, rate: ?string, amount: string, note: ?string}, total: string, effective_on: ?string, apps: array, review: bool, over: ?array}
     */
    public function preview(Workspace $workspace, Package $to, string $cycle): array
    {
        $subscription = $this->changeable($workspace);
        $kind         = $this->kind($subscription, $to, $cycle);

        // Offered on that cycle, and where the business is billed (Doc 15 Phase E3a).
        $this->availability->ensure($to, $cycle, $workspace);

        $amount       = $this->billing->price($to, $cycle, $workspace)
            ?? throw ValidationException::withMessages(['cycle' => "{$to->name}'s ".($cycle === WorkspaceSubscription::YEARLY ? 'yearly' : 'monthly').' price has not been announced yet.']);
        $credit       = $kind === self::UP ? $this->credit($workspace, $subscription, $to) : '0.00';

        // No more credit than the new price - nothing is paid back.
        $credit       = bccomp($credit, $amount, 2) > 0 ? $amount : $credit;

        // Phase J5b: down, the apps it turns off then, and whether what they stop is to be reviewed first.
        $apps         = $kind === self::DOWN ? $this->impact->apps($workspace, $to) : [];

        return [
            'kind'         => $kind,
            'package'      => $to,
            'cycle'        => $cycle,
            ...$this->billing->quote($workspace, $to, $cycle, $credit),
            'effective_on' => $kind === self::DOWN ? $subscription->period_ends_on->copy()->addDay()->toDateString() : null,
            'apps'         => $apps,
            'review'       => collect($apps)->contains(fn (array $app) => $app['stops'] !== []),
            // Over the lower plan's limits: who and what stays is chosen once the move is set (Doc 12 section 25), or after it.
            'over'         => $kind === self::DOWN ? $this->impact->over($workspace, $to) : null,
        ];
    }

    /**
     * Moves the business up - its invoice issued - or down at the period's
     * end, once what the apps it turns off stop has been $reviewed, where
     * there is any; answers what happens, as a sentence. A move down planned
     * is told to the business (SubscriptionNotices) - unless izSuite's admin
     * makes it, who tells it with the reason: not $tell.
     */
    public function apply(Workspace $workspace, Package $to, string $cycle, bool $reviewed = false, bool $tell = true): string
    {
        $change  = $this->preview($workspace, $to, $cycle);
        $was     = $this->subscriptions->for($workspace);

        if ($change['kind'] === self::DOWN && $change['review'] && ! $reviewed) {
            throw ValidationException::withMessages(['reviewed' => 'Review what stops when these apps turn off, then tick the box to confirm.']);
        }

        $current = $was->package->name;
        $open    = $this->invoices->openFor($workspace);

        if ($change['kind'] === self::UP) {
            if ($open?->kind === SubscriptionInvoice::UPGRADE) {
                $this->refuse('An upgrade is waiting for its payment already: pay it, or withdraw it to choose another.');
            }

            $invoice = DB::transaction(function () use ($workspace, $to, $cycle, $change, $open) {
                // The new plan starts a period of its own: a renewal of this one is not needed.
                if ($open?->kind === SubscriptionInvoice::RENEWAL) {
                    $this->billing->void($open);
                }

                return $this->billing->issue($workspace, $to, $cycle, null, null, SubscriptionInvoice::UPGRADE, $change['credit']);
            });

            ActivityLogService::record('updated', "Asked to upgrade from {$current} to {$to->name}, {$cycle}; invoice {$invoice->number} issued", $workspace, ['source' => 'api']);

            // izSuite's credit can cover it in full, which pays it at once (Doc 15 Phase C2b).
            return $invoice->isPaid()
                ? "Invoice {$invoice->number} is paid with izSuite's credit, and {$to->name} has started."
                : "Invoice {$invoice->number} is issued for {$invoice->currency} {$invoice->total}. {$to->name} starts as soon as izSuite confirms your payment.";
        }

        DB::transaction(function () use ($workspace, $to, $cycle, $open) {
            $this->subscriptions->save($workspace, ['scheduled_package_id' => $to->id, 'scheduled_cycle' => $cycle, 'cancels_at_period_end' => false]);

            // A renewal issued for the current plan gives way to one for the new.
            if ($open?->kind === SubscriptionInvoice::RENEWAL) {
                $this->billing->void($open);
            }

            $this->cycle->renewIfDue($this->subscriptions->for($workspace));
        });

        $on      = CarbonImmutable::parse($change['effective_on'])->format('j M Y');

        $turnsOff = collect($change['apps'])->whereNull('lite')->pluck('name')->implode(', ');
        $turnsOff = $turnsOff === '' ? '' : ($change['review'] ? "; turns off {$turnsOff}, what stops reviewed" : "; turns off {$turnsOff}");

        ActivityLogService::record('updated', "Scheduled a move from {$current} to {$to->name}, {$cycle}, on {$on}{$turnsOff}", $workspace, ['source' => 'api']);

        if ($tell) {
            $this->notices->downgradePlanned($workspace, $was->package, $was->cycle, $to, $cycle, $on, $change['apps']);
        }

        return "Your plan moves to {$to->name}, {$cycle}, on {$on}, when this paid period ends. Until then you keep {$current}.";
    }

    /** The move waiting for the period's end undone: the renewal is for the current plan again. The others who manage the subscription are told - unless izSuite's admin did it, and tells: not $tell. */
    public function undo(Workspace $workspace, bool $tell = true): string
    {
        $subscription = $this->subscriptions->for($workspace);

        if ($subscription?->status !== WorkspaceSubscription::ACTIVE || ! $subscription->scheduled_package_id) {
            $this->refuse('There is no plan change waiting to undo.');
        }

        $to           = $subscription->scheduledPackage->name;

        DB::transaction(function () use ($workspace) {
            $this->subscriptions->save($workspace, ['scheduled_package_id' => null, 'scheduled_cycle' => null]);

            if (($open = $this->invoices->openFor($workspace)) && $open->kind === SubscriptionInvoice::RENEWAL) {
                $this->billing->void($open);
            }

            $this->cycle->renewIfDue($this->subscriptions->for($workspace));
        });

        ActivityLogService::record('updated', "Kept {$subscription->package->name} instead of moving to {$to}", $workspace, ['source' => 'api']);

        if ($tell) {
            $this->notices->carriesOn($workspace, $subscription->package->name, "The move to {$to}");
        }

        return "You stay on {$subscription->package->name}, {$subscription->cycle}.";
    }

    /** Only an active subscription changes plan. */
    private function changeable(Workspace $workspace): WorkspaceSubscription
    {
        $subscription = $this->subscriptions->for($workspace);

        if ($subscription?->status !== WorkspaceSubscription::ACTIVE) {
            $this->refuse(match ($subscription?->status) {
                WorkspaceSubscription::TRIALING         => 'Your trial is not paid yet: plans change once it is.',
                WorkspaceSubscription::AWAITING_PAYMENT => 'Your plan has not started yet: withdraw its invoice to choose another.',
                WorkspaceSubscription::GRACE            => 'Pay the renewal first: plans change once the subscription is active again.',
                default                                 => 'Choose a plan first.',
            });
        }

        return $subscription;
    }

    /** Up or down - a higher plan, or monthly to yearly, is up. */
    private function kind(WorkspaceSubscription $subscription, Package $to, string $cycle): string
    {
        $from = $subscription->package;

        if ($to->isFree()) {
            throw ValidationException::withMessages(['package' => 'To move to Billing Starter, cancel your subscription: it ends with its paid period.']);
        }

        if ($to->id === $from->id && $cycle === $subscription->cycle) {
            throw ValidationException::withMessages(['package' => "Your business is on {$to->name}, {$cycle}, already."]);
        }

        $up   = $to->rank > $from->rank || ($to->rank === $from->rank && $cycle === WorkspaceSubscription::YEARLY);

        if ($up && $subscription->cycle === WorkspaceSubscription::YEARLY && $cycle === WorkspaceSubscription::MONTHLY) {
            throw ValidationException::withMessages(['cycle' => 'Choose the yearly price: the months left on your yearly plan count toward it.']);
        }

        return $up ? self::UP : self::DOWN;
    }

    /**
     * What the unused part of the paid period is worth, counted by the day
     * from today: what the period was paid before tax, times the days left
     * over the days it has - rounded down to the cent. Nothing across
     * currencies. The new invoice's tax is on its price less this.
     */
    private function credit(Workspace $workspace, WorkspaceSubscription $subscription, Package $to): string
    {
        $start  = $subscription->period_starts_on->toImmutable();
        $end    = $subscription->period_ends_on->toImmutable();
        $paid   = $this->invoices->paidFor($workspace, $start->toDateString());

        // The currency the new plan is invoiced in, for this business (Doc 15 Phase C3a).
        if (! $paid || $paid->currency !== $this->pricing->currencyFor($to, $workspace)) {
            return '0.00';
        }

        $today  = CarbonImmutable::parse($this->calendar->today($workspace)->toDateString());
        $days   = (int) round($start->diffInDays($end)) + 1;
        $unused = max(0, min($days, (int) round($today->diffInDays($end, false)) + 1));
        $cents  = intdiv((int) round((float) $paid->net() * 100) * $unused, $days);

        return number_format($cents / 100, 2, '.', '');
    }

    private function refuse(string $message): never
    {
        throw new HttpResponseException(response()->json(['message' => $message], 409));
    }
}
