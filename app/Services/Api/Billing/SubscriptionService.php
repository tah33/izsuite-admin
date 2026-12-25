<?php

namespace App\Services\Api\Billing;

use App\Models\Billing\Package;
use App\Models\Billing\Promotion;
use App\Models\Billing\SubscriptionInvoice;
use App\Models\Billing\WorkspaceSubscription;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\Billing\PackageRepository;
use App\Repositories\Billing\SubscriptionInvoiceRepository;
use App\Repositories\Billing\WorkspaceSubscriptionRepository;
use App\Repositories\User\WorkspaceBillingRepository;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Billing\PackagePricing;
use App\Services\Billing\PlanAvailability;
use App\Services\Billing\PlanTrials;
use App\Services\Billing\Promotions;
use App\Services\Billing\SubscriptionBilling;
use App\Services\Billing\SubscriptionChanges;
use App\Services\Billing\SubscriptionCycle;
use App\Services\Billing\SubscriptionNotices;
use App\Services\Billing\SubscriptionPdf;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Services\User\Apps\SyncAppsWithPackage;
use App\Services\User\Workspaces\PackageChangeImpact;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A business subscribing to a paid plan (Doc 13 Phase C1), paid by bank
 * transfer: with a trial the plan starts at once and its first invoice is
 * due as the trial ends; without one, izSuite issues the invoice and the
 * plan starts when izSuite confirms the payment. An invoice not yet paid
 * can be withdrawn, and takes the business's transfer reference. One trial
 * per business.
 *
 * Cancelling (Phase C2a): an active subscription runs to the end of its paid
 * period, then the business is on Billing Starter - undone until then; a
 * trial, or one in grace, ends at once. Changing plan (Phase C2b): up at
 * once, prorated and invoiced; down when the paid period ends
 * (SubscriptionChanges). An upgrade waiting for payment can be withdrawn.
 */
class SubscriptionService
{
    use RefusesConflicts;

    public function __construct(
        protected SubscriptionBilling $billing,
        protected SubscriptionCycle $cycle,
        protected SubscriptionChanges $changes,
        protected BillingService $billingService,
        protected SubscriptionPdf $pdf,
        protected WorkspaceSubscriptionRepository $subscriptions,
        protected SubscriptionInvoiceRepository $invoices,
        protected PackageRepository $packages,
        protected WorkspaceBillingRepository $billingDetails,
        protected BusinessCalendar $calendar,
        protected SyncAppsWithPackage $sync,
        protected Promotions $promotions,
        protected PackagePricing $pricing,
        protected PlanAvailability $availability,
        protected PackageChangeImpact $impact,
        protected ComingLimitsService $comingLimits,
        protected PlanTrials $trials,
        protected SubscriptionNotices $notices,
    ) {}

    /** What moving to plan $packageKey, $cycle, would cost and when (Phase C2b, SubscriptionChanges). */
    public function previewChange(Workspace $workspace, string $packageKey, string $cycle): array
    {
        return $this->changes->preview($workspace, $this->offered($packageKey), $cycle);
    }

    /** @return array{message: string, overview: array} up at once, its invoice issued; down when the paid period ends - what it turns off $reviewed, where asked (Doc 20 Phase J5b) */
    public function change(Workspace $workspace, User $user, string $packageKey, string $cycle, bool $reviewed = false): array
    {
        $message = $this->changes->apply($workspace, $this->offered($packageKey), $cycle, $reviewed);

        return ['message' => $message, 'overview' => $this->billingService->overview($workspace->fresh(), $user)];
    }

    /** @return array{message: string, overview: array} the move down waiting for the period's end undone */
    public function undoChange(Workspace $workspace, User $user): array
    {
        $message = $this->changes->undo($workspace);

        return ['message' => $message, 'overview' => $this->billingService->overview($workspace->fresh(), $user)];
    }

    /** @return array{message: string, overview: array} who and what stays active as the plan moves down, chosen beforehand (Doc 12 section 25) */
    public function chooseForMove(Workspace $workspace, User $user, array $memberIds, array $locationIds): array
    {
        $message = $this->comingLimits->choose($workspace, $user, $memberIds, $locationIds);

        return ['message' => $message, 'overview' => $this->billingService->overview($workspace->fresh(), $user)];
    }

    /** A plan still on offer, by its key. */
    private function offered(string $key): Package
    {
        return $this->packages->findOfferedByKey($key) ?? throw ValidationException::withMessages(['package' => 'Choose one of the plans on offer.']);
    }

    /**
     * What subscribing to plan $packageKey, $cycle, would come to (Phase D1):
     * its price and the tax on it, shown before it is chosen - less promotion
     * $code's discount, when it holds (Doc 15 Phase C3b), with what renewals
     * then cost - and the days of free trial first, the plan's or the code's
     * (PlanTrials).
     *
     * @return array{currency: string, amount: string, discount: string, promotion: ?string, credit: string, tax: array, total: string, renews_at: string, trial_days: int}
     */
    public function quote(Workspace $workspace, string $packageKey, string $cycle, ?string $code = null): array
    {
        $package   = $this->payable($workspace, $packageKey, $cycle);
        $promotion = $this->promotion($code, $workspace, $package, $cycle);

        return [
            ...$this->billing->quote($workspace, $package, $cycle, promotion: $promotion),
            'trial_days' => $this->trials->daysFor($package, $workspace, $promotion),
        ];
    }

    /** Promotion $code for subscribing to $package's $cycle - none without a code; refused, on the code field, when it does not hold. */
    private function promotion(?string $code, Workspace $workspace, Package $package, string $cycle, bool $lock = false): ?Promotion
    {
        return filled($code) ? $this->promotions->forSubscribing($code, $workspace, $package, $cycle, $this->pricing->currencyFor($package, $workspace), $lock) : null;
    }

    /** A paid plan on offer, by its key, with its price for $cycle announced. */
    private function payable(Workspace $workspace, string $packageKey, string $cycle): Package
    {
        $package = $this->packages->findOfferedByKey($packageKey);

        if (! $package || $package->isFree()) {
            throw ValidationException::withMessages(['package' => 'Choose one of the paid plans on offer.']);
        }

        // On that cycle, and where the business is billed (Doc 15 Phase E3a).
        $this->availability->ensure($package, $cycle, $workspace);

        if ($this->billing->price($package, $cycle, $workspace) === null) {
            throw ValidationException::withMessages(['cycle' => "{$package->name}'s ".($cycle === WorkspaceSubscription::YEARLY ? 'yearly' : 'monthly').' price has not been announced yet.']);
        }

        return $package;
    }

    /**
     * What cancelling would turn off (Doc 20 section 20.38 - Phase J5b): the
     * business then on Billing Starter, the apps it does not include, each
     * with what it stops, and whether that is to be reviewed first - and the
     * limits the business would be over there (Doc 13 section 13).
     *
     * @return array{apps: list<array{name: string, lite: ?string, stops: list<string>}>, review: bool, over: ?array}
     */
    public function cancellation(Workspace $workspace): array
    {
        $starter = $this->packages->starter();
        $apps    = $starter === null ? [] : $this->impact->apps($workspace, $starter);

        return [
            'apps'   => $apps,
            'review' => collect($apps)->contains(fn (array $app) => $app['stops'] !== []),
            'over'   => $starter === null ? null : $this->impact->over($workspace, $starter),
        ];
    }

    /**
     * Ends the paid plan: at the period's end, or a trial or one in grace at
     * once - Billing Starter then, a move down: what it turns off $reviewed
     * first, where it stops anything (Phase J5b).
     *
     * @return array{message: string, overview: array}
     */
    public function cancel(Workspace $workspace, User $user, bool $reviewed = false): array
    {
        $subscription = $this->subscriptions->for($workspace);
        $plan         = $subscription?->package?->name;
        $ends         = ($subscription?->status === WorkspaceSubscription::ACTIVE && ! $subscription->cancels_at_period_end)
            || in_array($subscription?->status, [WorkspaceSubscription::TRIALING, WorkspaceSubscription::GRACE], true);

        if ($ends && ! $reviewed && $this->cancellation($workspace)['review']) {
            throw ValidationException::withMessages(['reviewed' => 'Review what stops when these apps turn off, then tick the box to confirm.']);
        }

        if ($subscription?->status === WorkspaceSubscription::ACTIVE && ! $subscription->cancels_at_period_end) {
            $end     = $subscription->period_ends_on;

            DB::transaction(function () use ($workspace) {
                // A move down waiting for the same day gives way to it.
                $this->subscriptions->save($workspace, ['cancels_at_period_end' => true, 'scheduled_package_id' => null, 'scheduled_cycle' => null]);

                // Its renewal, if issued, is not to be paid now.
                if (($open = $this->invoices->openFor($workspace)) && $open->kind === SubscriptionInvoice::RENEWAL) {
                    $this->billing->void($open);
                }
            });

            ActivityLogService::record('cancelled', "Cancelled the {$plan} subscription; it ends after {$end->format('j M Y')}", $workspace, ['source' => 'api']);

            $this->notices->cancellationPlanned($workspace, $subscription);

            $message = "{$plan} stays until {$end->format('j M Y')}. Then your business moves to Billing Starter, the free plan.";
        } elseif (in_array($subscription?->status, [WorkspaceSubscription::TRIALING, WorkspaceSubscription::GRACE], true)) {
            $this->cycle->end($subscription, 'cancelled');

            $message = "{$plan} is cancelled. Your business is on Billing Starter, the free plan.";
        } else {
            $this->refuse($subscription?->status === WorkspaceSubscription::AWAITING_PAYMENT
                ? 'Your plan has not started yet: withdraw its invoice instead.'
                : 'There is no paid subscription to cancel.');
        }

        return ['message' => $message, 'overview' => $this->billingService->overview($workspace->fresh(), $user)];
    }

    /** @return array{message: string, overview: array} the cancellation undone, before the period ends - its renewal issued if it is due */
    public function resume(Workspace $workspace, User $user): array
    {
        $subscription = $this->subscriptions->for($workspace);

        if ($subscription?->status !== WorkspaceSubscription::ACTIVE || ! $subscription->cancels_at_period_end) {
            $this->refuse('There is no cancellation to undo.');
        }

        $this->subscriptions->save($workspace, ['cancels_at_period_end' => false]);
        $this->cycle->renewIfDue($subscription->refresh());

        ActivityLogService::record('updated', "Kept the {$subscription->package->name} subscription", $workspace, ['source' => 'api']);

        $this->notices->carriesOn($workspace, $subscription->package->name, 'Its cancellation');

        return [
            'message'  => "{$subscription->package->name} carries on. Its renewal invoice comes ".SubscriptionCycle::RENEWAL_DAYS.' days before the period ends.',
            'overview' => $this->billingService->overview($workspace->fresh(), $user),
        ];
    }

    /** @return array{message: string, overview: array} - with promotion $code's discount on its first invoice, when it holds (Doc 15 Phase C3b) */
    public function subscribe(Workspace $workspace, User $user, string $packageKey, string $cycle, ?string $code = null): array
    {
        $subscription = $this->subscriptions->for($workspace);

        if ($subscription?->isCurrent()) {
            $this->refuse('Your business already has a subscription. Changing it comes soon.');
        }

        $package      = $this->payable($workspace, $packageKey, $cycle);

        if (! $this->billingDetails->for($workspace)) {
            throw ValidationException::withMessages(['billing' => 'Add your billing details first: the invoice is made out to them.']);
        }

        // Checked first, so a code that does not hold is said before anything changes.
        $promotion    = $this->promotion($code, $workspace, $package, $cycle);

        // One trial per business, and only for a plan it is not on already - the plan's own, or the code's (Doc 13 section 12).
        $today        = $this->calendar->today($workspace);
        $trial        = $this->trials->daysFor($package, $workspace, $promotion);

        $invoice      = DB::transaction(function () use ($workspace, $user, $package, $cycle, $today, $trial, $code) {
            // Held while the invoice takes it: its last use cannot go twice.
            $promotion = $this->promotion($code, $workspace, $package, $cycle, lock: true);

            if (! $trial) {
                $this->subscriptions->save($workspace, ['package_id' => $package->id, 'cycle' => $cycle, 'status' => WorkspaceSubscription::AWAITING_PAYMENT, 'period_starts_on' => null, 'period_ends_on' => null]);

                return $this->billing->issue($workspace, $package, $cycle, promotion: $promotion);
            }

            $last = $today->addDays($trial - 1);

            $this->subscriptions->save($workspace, [
                'package_id'      => $package->id, 'cycle' => $cycle, 'status' => WorkspaceSubscription::TRIALING, 'started_on' => $today->toDateString(), ...WorkspaceSubscription::NOTHING_LEFT,
                'trial_starts_on' => $today->toDateString(), 'trial_ends_on' => $last->toDateString(), 'period_starts_on' => null, 'period_ends_on' => null,
            ]);
            $this->sync->changePackage($workspace, $package, $user);

            return $this->billing->issue($workspace, $package, $cycle, $last->addDay(), $last, promotion: $promotion);
        });

        // The price it pays from now on, its first invoice's (Doc 15 Phase C3a) - kept for its renewals.
        $this->subscriptions->save($workspace, [...$this->billing->pricePaid($invoice), 'next_price' => null, 'next_price_from' => null]);

        $what         = $trial ? "Started a {$trial}-day trial of {$package->name}" : "Subscribed to {$package->name}";

        ActivityLogService::record('created', "{$what} ({$cycle}); invoice {$invoice->number} issued".($invoice->promotion_code ? " with code {$invoice->promotion_code}" : ''), $workspace, ['source' => 'api']);

        // izSuite's credit (Doc 15 Phase C2b), or a promotion taking the whole price off (Phase C3b), settles the invoice at once.
        $paid         = match (true) {
            ! $invoice->isPaid()                                          => null,
            $invoice->paid_with === SubscriptionBilling::PAID_WITH_CREDIT => "paid with izSuite's credit",
            default                                                       => "settled by code {$invoice->promotion_code}, with nothing to pay",
        };

        return [
            'message'  => match (true) {
                $trial && $paid => "Your {$trial}-day {$package->name} trial has started, and invoice {$invoice->number} for the plan after it is {$paid}.",
                $trial > 0      => "Your {$trial}-day {$package->name} trial has started. Invoice {$invoice->number} is due by {$invoice->due_on->format('j M Y')}.",
                $paid !== null  => "Invoice {$invoice->number} is issued and {$paid}. {$package->name} has started.",
                default         => "Invoice {$invoice->number} is issued. {$package->name} starts as soon as izSuite confirms your bank transfer.",
            },
            'overview' => $this->billingService->overview($workspace->fresh(), $user),
        ];
    }

    /** @return array{message: string, overview: array} the invoice waiting for the first payment withdrawn - and the subscription with it */
    public function withdraw(Workspace $workspace, User $user): array
    {
        $invoice      = $this->invoices->openFor($workspace);
        $subscription = $this->subscriptions->for($workspace);
        $upgrade      = $invoice?->kind === SubscriptionInvoice::UPGRADE;

        if (! $invoice || (! $upgrade && $subscription?->status !== WorkspaceSubscription::AWAITING_PAYMENT)) {
            $this->refuse('There is no invoice waiting for a first payment, or an upgrade, to withdraw.');
        }

        $this->billing->void($invoice);

        ActivityLogService::record('cancelled', "Withdrew invoice {$invoice->number} for {$invoice->package_name}", $workspace, ['source' => 'api']);

        return [
            'message'  => $upgrade
                ? "Invoice {$invoice->number} is withdrawn. You stay on {$subscription->package->name}."
                : "Invoice {$invoice->number} is withdrawn. Choose a plan again whenever you are ready.",
            'overview' => $this->billingService->overview($workspace->fresh(), $user),
        ];
    }

    /** The reference the business gave its bank transfer, so izSuite can match the payment - on an open invoice. */
    public function saveReference(Workspace $workspace, int $id, ?string $reference): SubscriptionInvoice
    {
        $invoice = $this->find($workspace, $id);

        if (! $invoice->isOpen()) {
            $this->refuse('Only an invoice still to be paid takes a transfer reference.');
        }

        $this->invoices->update($invoice, ['transfer_reference' => $reference]);

        ActivityLogService::record('updated', ($reference ? 'Added the transfer reference to' : 'Removed the transfer reference from')." invoice {$invoice->number}", $workspace, ['source' => 'api']);

        return $invoice;
    }

    public function history(Workspace $workspace, int $perPage): LengthAwarePaginator
    {
        return $this->invoices->pageFor($workspace, $perPage);
    }

    /** @return array{0: string, 1: string} an invoice's PDF - or its receipt's, once paid - and its file name */
    public function pdf(Workspace $workspace, int $id, bool $receipt): array
    {
        $invoice = $this->find($workspace, $id);

        abort_if($receipt && ! $invoice->isPaid(), 404, 'This invoice has no receipt yet.');

        return $this->pdf->render($invoice, $receipt);
    }

    /** Another business's invoice answers like one that does not exist. */
    private function find(Workspace $workspace, int $id): SubscriptionInvoice
    {
        return $this->invoices->findFor($workspace, $id) ?? abort(404, 'Invoice not found.');
    }
}
