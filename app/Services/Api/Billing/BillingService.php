<?php

namespace App\Services\Api\Billing;

use App\Models\Billing\SubscriptionInvoice;
use App\Models\Billing\SubscriptionPayment;
use App\Models\Billing\WorkspaceCard;
use App\Models\Billing\WorkspaceSubscription;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceBilling;
use App\Repositories\Billing\SubscriptionInvoiceRepository;
use App\Repositories\Billing\WorkspaceSubscriptionRepository;
use App\Repositories\User\WorkspaceBillingRepository;
use App\Services\Api\Apps\PublicCatalog;
use App\Services\Billing\CardPayments;
use App\Services\Billing\SubscriptionCredits;
use App\Services\Shared\ActivityLogService;
use App\Services\User\Workspaces\PlanLimits;
use App\Support\SettingChanges;

/**
 * Settings > Apps & Subscription's billing side (Doc 13 section 11), for
 * the owner and roles with Manage Subscription: the business's plan and its
 * status, the plans to compare it with, and the billing details its izSuite
 * invoices go to.
 *
 * The status is its subscription's - on a trial, awaiting its first
 * payment, or active for a paid period (Phase C1, SubscriptionService) -
 * else Free on Billing Starter, or Active on a plan izSuite set it up with
 * in the admin. An invoice still to be paid comes with it, and whether the
 * business's one trial is still to be had.
 *
 * A business over its plan's user or location limit - moved to a lower plan
 * - says so, and whether $user is the owner who chooses what stays active
 * (Doc 13 section 14, OverLimitService). One that will be, once a move
 * waiting for the period's end happens, says that too: its owner can choose
 * beforehand (Doc 12 section 25, ComingLimitsService).
 *
 * Whether invoices can be paid by card, and the business's saved card
 * (Phase D2, CardPayments).
 */
class BillingService
{
    public function __construct(
        protected WorkspaceBillingRepository $billingRepository,
        protected WorkspaceSubscriptionRepository $subscriptions,
        protected SubscriptionInvoiceRepository $invoices,
        protected PublicCatalog $catalog,
        protected PlanLimits $planLimits,
        protected CardPayments $cardPayments,
        protected SubscriptionCredits $credits,
        protected ComingLimitsService $comingLimits,
    ) {}

    /**
     * @return array{package: array|null, status: string, subscription: ?WorkspaceSubscription, left: ?WorkspaceSubscription, renewed_until: mixed, open_invoice: ?SubscriptionInvoice,
     *               packages: list<array>, details: ?WorkspaceBilling, excess: ?array, coming: ?array, card_payments: bool, card: ?WorkspaceCard}
     */
    public function overview(Workspace $workspace, User $user): array
    {
        $current      = $workspace->package;
        $subscription = $this->subscriptions->for($workspace);
        $subscribed   = $subscription?->isCurrent() ? $subscription : null;
        $free         = $current === null || $current->isFree();
        // Back on the free plan after a paid one: how that ended (Doc 13 section 12).
        $status       = $subscribed?->status ?? ($free ? $subscription?->endedAs() ?? 'free' : 'active');

        // A renewal paid before the period ends: the plan is paid up to its end.
        $renewal      = $subscribed?->status === WorkspaceSubscription::ACTIVE && $subscribed->period_ends_on
            ? $this->invoices->renewalFor($workspace, $subscribed->period_ends_on->copy()->addDay()->toDateString())
            : null;

        $open         = $this->invoices->openFor($workspace);
        // The saved card's last try for it, when it did not go through (Phase D3).
        $failure      = $open ? $this->cardPayments->lastFailure($open) : null;
        $shown        = match (true) {
            $status !== WorkspaceSubscription::ACTIVE || ! $subscribed => $status,
            $subscribed->cancels_at_period_end                         => 'cancellation_scheduled',
            // Past due: the renewal's card refused while the paid period still runs.
            $failure && $failure->status !== SubscriptionPayment::PROCESSING && $open->kind === SubscriptionInvoice::RENEWAL => 'past_due',
            $subscribed->isDowngraded()                                => WorkspaceSubscription::DOWNGRADED,
            default                                                    => $status,
        };

        return [
            // Its branding by the plan's terms it is held to (Doc 15 Phase E3b).
            'package'         => $current ? ['key' => $current->key, 'name' => $current->name, 'removes_branding' => (bool) $workspace->terms()?->removes_branding] : null,
            'status'          => $shown,
            'subscription'    => $subscribed,
            // The plan it left - moved down from, or ended - while the status speaks of it.
            'left'            => in_array($shown, [WorkspaceSubscription::DOWNGRADED, WorkspaceSubscription::SUSPENDED, WorkspaceSubscription::CANCELLED], true) ? $subscription : null,
            'renewed_until'   => $renewal?->isPaid() ? $renewal->period_ends_on : null,
            'open_invoice'    => $open,
            'last_charge'     => $failure,
            'packages'        => array_map(fn (array $package) => [...$package, 'current' => $package['key'] === $current?->key], $this->catalog->packages($workspace)),
            'details'         => $this->billingRepository->for($workspace),
            'excess'          => $this->excess($workspace, $user),
            'coming'          => $this->comingLimits->overview($workspace, $user, $subscription),
            'card_payments'   => $this->cardPayments->available($workspace),
            'card'            => $this->cardPayments->card($workspace),
            // izSuite's credit not used yet, by currency (Doc 15 Phase C2b).
            'credits'         => $this->credits->balances($workspace),
        ];
    }

    /** @return array{users: ?array, locations: ?array, can_choose: bool}|null the limits passed, each used of its limit - null within all */
    private function excess(Workspace $workspace, User $user): ?array
    {
        $usage     = $this->planLimits->usage($workspace);
        $users     = $usage['users']['state'] === 'over' ? $usage['users'] : null;
        $locations = $usage['locations']['state'] === 'over' ? $usage['locations'] : null;

        return $users || $locations ? ['users' => $users, 'locations' => $locations, 'can_choose' => $workspace->isOwnedBy($user)] : null;
    }

    /** Saves the billing details (Doc 13 sections 11 and 21), recording what changed. */
    public function saveDetails(Workspace $workspace, array $data): WorkspaceBilling
    {
        $before  = $this->billingRepository->for($workspace)?->only(array_keys($data)) ?? [];
        $details = $this->billingRepository->save($workspace, $data);

        ActivityLogService::record('updated', 'Changed the billing details', $workspace, [
            'source'  => 'api',
            'changes' => SettingChanges::between($before, $details->only(array_keys($data))),
        ]);

        return $details;
    }
}
