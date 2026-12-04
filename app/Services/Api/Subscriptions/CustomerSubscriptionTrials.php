<?php

namespace App\Services\Api\Subscriptions;

use App\Exceptions\SubscriptionInvoiceRefused;
use App\Mail\RecordMail;
use App\Models\User\CustomerPlan;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionEvent;
use App\Models\User\CustomerSubscriptionLine;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerSubscriptionEventRepository;
use App\Repositories\User\CustomerSubscriptionPeriodRepository;
use App\Repositories\User\CustomerSubscriptionRepository;
use App\Repositories\User\CustomerSubscriptionSettingRepository;
use App\Repositories\User\EmailSettingRepository;
use App\Services\Api\Documents\EmailSettingService;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\WorkspaceAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Trials (Doc 20 section 20.15 - Phase D1). A draft with a trial is started
 * rather than activated: Trialing until the day its trial ends - billed no
 * recurring charges meanwhile - the customer's agreement to be billed after
 * it kept where it was confirmed. Where its plan says so, its one-time
 * charges are invoiced as it starts, on an invoice of their own - a row of
 * its billing periods, "SUB-00001/Setup" - else with its first invoice after
 * the trial.
 *
 * - Its trial-ending notice: so many days before it ends (Settings →
 *   Customer Subscriptions), its customer is e-mailed when it ends and what
 *   then happens - once.
 * - As it ends, by the business's day, the hourly schedule makes it active -
 *   where its plan makes trials active by themselves and the customer agreed
 *   to be billed - or Expired: no invoice is made for an expired trial.
 * - By hand, under Activate Subscriptions: made active now, the customer's
 *   agreement confirmed - its trial ends today, and billing starts today, or
 *   on its anchor where that is a later day within a period. Under Cancel
 *   Immediately: cancelled, with why - nothing is ever invoiced for it.
 * - Each step is kept in its history, and in the Activity Log.
 */
class CustomerSubscriptionTrials
{
    use RefusesConflicts;

    public function __construct(
        protected CustomerSubscriptionRepository $subscriptions,
        protected CustomerSubscriptionEventRepository $events,
        protected CustomerSubscriptionPeriodRepository $periods,
        protected CustomerSubscriptionSettingRepository $settings,
        protected CustomerSubscriptionPeriods $reckon,
        protected CustomerSubscriptionInvoicing $invoicing,
        protected CustomerSubscriptionSchedule $schedule,
        protected EmailSettingRepository $emailSettings,
        protected EmailSettingService $emailSettingService,
        protected BusinessCalendar $calendar,
        protected WorkspaceAccess $access,
    ) {}

    /**
     * Inside the transaction that starts it, its checks passed
     * (CustomerSubscriptionService): $subscription Trialing, with the day
     * its first invoice is due once it is active, and - where its plan says
     * so - its one-time charges invoiced now. Returns their row, to be sent
     * once the transaction is over (started()). Refused when their invoice
     * cannot be made - no rate for its currency, say: nothing is kept.
     */
    public function start(Workspace $workspace, CustomerSubscription $subscription, User $user, bool $agreed, ?string $agreement): ?CustomerSubscriptionPeriod
    {
        $today = $this->today($workspace);
        $end   = $subscription->trial_end_date->toDateString();

        $this->subscriptions->update($subscription, [
            'status'            => CustomerSubscription::TRIALING,
            'trial_started_at'  => now(),
            'trial_started_by'  => $user->id,
            'agreed_at'         => $agreed ? now() : null,
            'agreement'         => $agreed ? (trim((string) $agreement) ?: null) : null,
            'next_invoice_date' => $this->firstInvoiceDate($subscription, $subscription->anchor_date->toDateString()),
            'updated_by'        => $user->id,
        ]);

        $this->events->record($subscription, CustomerSubscriptionEvent::TRIAL_STARTED, CustomerSubscription::DRAFT, $today,
            "Its trial from {$this->day($workspace, $subscription->start_date->toDateString())}, ending on {$this->day($workspace, $end)}. "
            .($agreed ? 'The customer agreed to be billed after it.' : 'The customer has not yet agreed to be billed after it.'), $user);

        $billing = $this->subscriptions->lockForBilling($workspace, $subscription->id);

        if ($billing->trial_charges !== CustomerPlan::TRIAL_CHARGES_START
            || ! $billing->lines->concat($billing->addons)->contains(fn (CustomerSubscriptionLine $line) => $line->billing_model === CustomerPlan::ONE_TIME)) {
            return null;
        }

        $period = $this->periods->saveSetup($billing, [
            'starts_on'   => $billing->start_date->toDateString(),
            'ends_on'     => CarbonImmutable::parse($end)->subDay()->toDateString(),
            'bill_on'     => $today,
            'status'      => CustomerSubscriptionPeriod::INVOICED,
            'invoiced_on' => $today,
            'late'        => false,
            'attempts'    => 1,
            'made_by'     => $user->id,
        ]);
        $draft = $billing->invoice_method === CustomerSubscription::INVOICE_DRAFT;

        try {
            $invoice = $this->invoicing->make($workspace, $billing, $period, $today, ! $draft, $user);
        } catch (SubscriptionInvoiceRefused $e) {
            $this->refuse("Its one-time charges are invoiced as its trial starts, and their invoice could not be made: {$e->getMessage()}");
        }

        return $this->reckon->finish($billing, $period, $invoice, $draft);
    }

    /** Once the transaction that started a trial is over: its one-time charges' invoice e-mailed where it says so, and told. */
    public function started(Workspace $workspace, ?CustomerSubscriptionPeriod $setup): void
    {
        if ($setup !== null) {
            $this->reckon->sent($workspace, [$setup->load('subscription.contact')], null);
        }
    }

    /**
     * Under Activate Subscriptions: made active from its trial now, the
     * customer's agreement confirmed ($agreement how). Its trial ends today
     * if it has not ended: billing starts today - or on its anchor still,
     * where that was set later than its trial's end and is within a billing
     * period of today.
     */
    public function convert(Workspace $workspace, int $id, User $user, ?string $agreement): CustomerSubscription
    {
        $this->find($workspace, $id);

        $today        = $this->today($workspace);
        $subscription = DB::transaction(function () use ($workspace, $id, $user, $agreement, $today) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $id);

            if (! $subscription->isTrialing()) {
                $this->refuse("{$subscription->number} is not in its trial.");
            }

            $end    = $subscription->trial_end_date->toDateString();
            $anchor = $subscription->anchor_date->toDateString();
            $note   = "By hand, as its trial ended on {$this->day($workspace, $end)}.";

            if ($today < $end) {
                $within = $this->schedule->periodStart($today, $subscription->interval_count, $subscription->interval_unit, 1)->toDateString();
                $anchor = $anchor === $end || $anchor >= $within ? $today : $anchor;
                $days   = (int) CarbonImmutable::parse($today)->diffInDays(CarbonImmutable::parse($end));
                $note   = "By hand, {$days} ".($days === 1 ? 'day' : 'days')." before its trial was to end on {$this->day($workspace, $end)}.";
                $end    = $today;
            }

            $this->subscriptions->update($subscription, [
                'status'            => CustomerSubscription::ACTIVE,
                'trial_end_date'    => $end,
                'anchor_date'       => $anchor,
                'next_invoice_date' => $this->firstInvoiceDate($subscription, $anchor),
                'activated_at'      => now(),
                'activated_by'      => $user->id,
                'activation_source' => CustomerSubscription::SOURCE_TRIAL,
                'agreed_at'         => now(),
                'agreement'         => trim((string) $agreement) ?: $subscription->agreement,
                'updated_by'        => $user->id,
            ]);
            $this->events->record($subscription, CustomerSubscriptionEvent::CONVERTED, CustomerSubscription::TRIALING, $end, $note, $user);

            return $subscription;
        });

        ActivityLogService::record('updated', "Made subscription {$subscription->number} active from its trial, billed from {$this->day($workspace, $subscription->anchor_date->toDateString())}", $subscription, ['source' => 'api']);

        return $this->subscriptions->loadShown($subscription->refresh());
    }

    /** Under Cancel Immediately: a trial cancelled, with why - nothing more is invoiced for it. */
    public function cancel(Workspace $workspace, int $id, User $user, string $reason): CustomerSubscription
    {
        $this->find($workspace, $id);

        $reason       = trim($reason);
        $subscription = DB::transaction(function () use ($workspace, $id, $user, $reason) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $id);

            if (! $subscription->isTrialing()) {
                $this->refuse("Only a subscription in its trial is cancelled here: {$subscription->number} is ".str_replace('_', ' ', $subscription->status).'.');
            }

            // Ended, it has no invoice to come.
            $this->subscriptions->update($subscription, [
                'status'            => CustomerSubscription::CANCELLED,
                'ended_at'          => now(),
                'ended_by'          => $user->id,
                'end_reason'        => $reason,
                'next_invoice_date' => null,
                'updated_by'        => $user->id,
            ]);
            $this->events->record($subscription, CustomerSubscriptionEvent::CANCELLED, CustomerSubscription::TRIALING, $this->today($workspace), $reason, $user);

            return $subscription;
        });

        ActivityLogService::record('updated', "Cancelled subscription {$subscription->number} in its trial: {$reason}", $subscription, ['source' => 'api']);

        return $this->subscriptions->loadShown($subscription->refresh());
    }

    /**
     * The schedule's run for $workspace, by its $today: each trial whose end
     * has come made active or expired; then each ending soon told so, once.
     * One's trouble never stops the others'.
     *
     * @return array{converted: int, expired: int, told: int}
     */
    public function run(Workspace $workspace, string $today): array
    {
        $done = ['converted' => 0, 'expired' => 0, 'told' => 0];

        foreach ($this->subscriptions->trialsEnded($workspace, $today) as $id) {
            try {
                $outcome = $this->end($workspace, $id, $today);
                $outcome && $done[$outcome]++;
            } catch (Throwable $e) {
                report($e);
            }
        }

        $days = $this->settings->forWorkspace($workspace)->trial_notice_days;

        if ($days > 0) {
            foreach ($this->subscriptions->trialNoticesDue($workspace, $today, CarbonImmutable::parse($today)->addDays($days)->toDateString()) as $id) {
                try {
                    $this->tell($workspace, $id, $today) && $done['told']++;
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }

        return $done;
    }

    /** Its trial over: made active where its plan converts trials and the customer agreed, else Expired. Returns which - none: not due. */
    private function end(Workspace $workspace, int $id, string $today): ?string
    {
        return DB::transaction(function () use ($workspace, $id, $today) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $id);

            if (! $subscription?->isTrialing() || $subscription->trial_end_date->toDateString() > $today) {
                return null;
            }

            $end = $subscription->trial_end_date->toDateString();
            $day = $this->day($workspace, $end);

            if ($subscription->trial_auto_convert && $subscription->agreed_at !== null) {
                $this->subscriptions->update($subscription, [
                    'status'            => CustomerSubscription::ACTIVE,
                    'activated_at'      => now(),
                    'activated_by'      => null,
                    'activation_source' => CustomerSubscription::SOURCE_TRIAL,
                ]);
                $this->events->record($subscription, CustomerSubscriptionEvent::CONVERTED, CustomerSubscription::TRIALING, $end, 'As its trial ended, the customer having agreed to be billed.', null);
                ActivityLogService::record('updated', "Made subscription {$subscription->number} active as its trial ended on {$day}", $subscription, ['source' => 'system']);

                return 'converted';
            }

            $why = $subscription->trial_auto_convert ? 'the customer had not agreed to be billed' : 'its plan does not make a trial active by itself';

            $this->subscriptions->update($subscription, [
                'status'            => CustomerSubscription::EXPIRED,
                'ended_at'          => now(),
                'ended_by'          => null,
                'end_reason'        => "Its trial ended on {$day} without being made active: {$why}.",
                'next_invoice_date' => null,
            ]);
            $this->events->record($subscription, CustomerSubscriptionEvent::EXPIRED, CustomerSubscription::TRIALING, $end, ucfirst($why).'.', null);
            ActivityLogService::record('updated', "Subscription {$subscription->number}'s trial ended on {$day} and it expired: {$why}", $subscription, ['source' => 'system']);

            return 'expired';
        });
    }

    /**
     * Its trial-ending notice, once: its customer e-mailed when it ends and
     * what then happens - or, with no address, the notice kept as not sent.
     * An e-mail that cannot be queued is tried again on the next run.
     */
    private function tell(Workspace $workspace, int $id, string $today): bool
    {
        $subscription = DB::transaction(function () use ($workspace, $id, $today) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $id);

            if (! $subscription?->isTrialing() || $subscription->trial_notice !== null || $subscription->trial_end_date->toDateString() <= $today) {
                return null;
            }

            return $this->subscriptions->update($subscription, [
                'trial_notice'    => filled($subscription->contact?->email) ? CustomerSubscription::NOTICE_EMAILED : CustomerSubscription::NOTICE_NO_EMAIL,
                'trial_notice_at' => now(),
            ]);
        });

        if ($subscription === null) {
            return false;
        }

        $name = $subscription->contact?->name;
        $day  = $this->day($workspace, $subscription->trial_end_date->toDateString());

        if ($subscription->trial_notice === CustomerSubscription::NOTICE_NO_EMAIL) {
            ActivityLogService::record('updated', "Could not tell {$name} that the trial of subscription {$subscription->number} ends on {$day}: they have no e-mail address", $subscription, ['source' => 'system']);

            return true;
        }

        try {
            $setting = $this->emailSettings->forWorkspace($workspace);
            $sender  = $this->emailSettingService->senderName($workspace, $setting);

            Mail::to($subscription->contact->email)->queue(new RecordMail(
                "Your trial of {$subscription->plan?->name} ends on {$day}",
                $this->noticeText($workspace, $subscription, $day, $sender),
                $sender,
                $this->emailSettingService->replyTo($workspace, $setting),
                [],
            ));
        } catch (Throwable $e) {
            report($e);
            $this->subscriptions->update($subscription, ['trial_notice' => null, 'trial_notice_at' => null]);

            return false;
        }

        ActivityLogService::record('updated', "E-mailed {$name} that the trial of subscription {$subscription->number} ends on {$day}", $subscription, ['source' => 'system']);

        return true;
    }

    /** The notice's words: when the trial ends, then what - billed as agreed, from its first invoice's day, or ended. */
    private function noticeText(Workspace $workspace, CustomerSubscription $subscription, string $day, string $sender): string
    {
        $then = $subscription->trial_auto_convert && $subscription->agreed_at !== null
            ? "From then on it is billed {$subscription->currency} ".number_format((float) $subscription->amount, 2).' '
                .lcfirst(CustomerPlan::intervalLabel($subscription->interval_count, $subscription->interval_unit)).', before tax, as agreed - its first invoice on '
                .$this->day($workspace, $subscription->next_invoice_date->toDateString()).'.'
            : 'It ends then. To go on with it, reply to this e-mail.';

        return "Dear {$subscription->contact?->name},\n\nYour trial of {$subscription->plan?->name} (subscription {$subscription->number}) ends on {$day}.\n\n{$then}\n\n{$sender}";
    }

    /** The day its first invoice is due from $anchor: its first period's billing day. */
    private function firstInvoiceDate(CustomerSubscription $subscription, string $anchor): string
    {
        return $this->schedule->invoiceDate($anchor, $subscription->interval_count, $subscription->interval_unit, $subscription->timing, 0)->toDateString();
    }

    private function find(Workspace $workspace, int $id): CustomerSubscription
    {
        return $this->subscriptions->findFor($workspace, $id, $this->access->locations()) ?? abort(404, 'Subscription not found.');
    }

    private function today(Workspace $workspace): string
    {
        return $this->calendar->today($workspace)->toDateString();
    }

    private function day(Workspace $workspace, string $day): string
    {
        return date($workspace->date_format ?: 'd M Y', strtotime($day));
    }
}
