<?php

namespace App\Services\Api\Subscriptions;

use App\Mail\RecordMail;
use App\Models\User\CustomerPlan;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionChange;
use App\Models\User\CustomerSubscriptionEvent;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerSubscriptionChangeRepository;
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
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Terms and their renewal (Doc 20 section 20.21 - Phase E4b). A subscription
 * whose plan version has a term - so many of its billing periods - runs term
 * by term, renewed as its plan version says, or as chosen on its draft:
 *
 * - Automatic Renewal: as a term ends, the next begins by itself.
 * - Manual Renewal: the next begins once someone under Renew Subscriptions
 *   confirms it - with the customer's confirmation, and how, where the
 *   settings ask for it - else it expires as its term ends.
 * - Fixed-Term Expiry: it expires as its term ends, unless renewed so.
 *
 * - Hourly, after the invoices - its last period billed in arrears is
 *   invoiced first, a failed one tried again before it expires - and the
 *   cancellations: each whose renewal day has come is renewed, its term's
 *   number and first period moved on, or expires - nothing is billed from
 *   that day, and a change waiting for its next renewal is cancelled. One
 *   paused with its term extended waits until it resumes; one whose
 *   cancellation is scheduled is never renewed - it is cancelled by then.
 * - So many days before (Settings → Customer Subscriptions), its customer is
 *   reminded, once a term, that it renews - or ends.
 * - Its renewal changed (Change Renewal) - automatic renewal stopped, say -
 *   and a renewal confirmed by hand withdrawn, while its next term is not
 *   invoiced ahead.
 * - Each step is kept in its history, and in the Activity Log.
 */
class CustomerSubscriptionRenewals
{
    use RefusesConflicts;

    /** A customer is reminded at most this many days before a renewal - and so the schedule looks this far ahead. */
    public const MOST_NOTICE_DAYS = 365;

    /** At most this many terms of one subscription renewed in a run: a long-missed daily term catches up over several. */
    private const MOST_A_RUN = 31;

    public function __construct(
        protected CustomerSubscriptionRepository $subscriptions,
        protected CustomerSubscriptionEventRepository $events,
        protected CustomerSubscriptionChangeRepository $changes,
        protected CustomerSubscriptionPeriodRepository $periods,
        protected CustomerSubscriptionSettingRepository $settings,
        protected CustomerSubscriptionPeriods $reckon,
        protected EmailSettingRepository $emailSettings,
        protected EmailSettingService $emailSettingService,
        protected BusinessCalendar $calendar,
        protected WorkspaceAccess $access,
    ) {}

    /**
     * Its term as its page shows it: how long, which, its days and the day
     * the next begins, whether it is renewed then - and, this term, who
     * confirmed its renewal by hand, and how its customer was reminded - and
     * whether a renewal by hand needs the customer's confirmation. None: it
     * has no term.
     */
    public function shown(Workspace $workspace, CustomerSubscription $subscription): ?array
    {
        $term = $this->reckon->term($subscription);

        if ($term === null) {
            return null;
        }

        $now     = fn (?int $term) => $term !== null && $term === $subscription->term_number;
        $renewer = $subscription->renewer;

        return [
            'label'     => CustomerPlan::termLabel($subscription->term_periods, $subscription->interval_count, $subscription->interval_unit),
            'number'    => $subscription->term_number,
            ...$term,
            'renews'    => $subscription->renews(),
            'renewed'   => $now($subscription->renewed_term) ? [
                'by'           => $renewer ? trim("{$renewer->first_name} {$renewer->last_name}") : null,
                'at'           => $subscription->renewed_at?->toIso8601String(),
                'confirmation' => $subscription->renewal_confirmation,
            ] : null,
            'notice'    => $now($subscription->renewal_notice_term) ? ['status' => $subscription->renewal_notice, 'at' => $subscription->renewal_notice_at?->toIso8601String()] : null,
            'needs_confirmation' => (bool) $this->settings->forWorkspace($workspace)->renewal_confirmation,
        ];
    }

    /**
     * Under Renew Subscriptions: its next term confirmed - one renewed by
     * hand, or a fixed term renewed - with the customer's confirmation and
     * how, where the settings ask for it.
     */
    public function renew(Workspace $workspace, int $id, User $user, array $data): CustomerSubscription
    {
        $this->subscriptions->findFor($workspace, $id, $this->access->locations()) ?? abort(404, 'Subscription not found.');

        $confirmed = (bool) ($data['confirmed'] ?? false);

        if ($this->settings->forWorkspace($workspace)->renewal_confirmation && ! $confirmed) {
            throw ValidationException::withMessages(['confirmed' => 'A renewal needs the customer\'s confirmation: tick it once they have confirmed it, and say how.']);
        }

        [$subscription, $term] = DB::transaction(function () use ($workspace, $id, $user, $data, $confirmed) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $id);

            $this->checkRunning($workspace, $subscription);

            if ($subscription->renewal === CustomerPlan::RENEWAL_AUTOMATIC) {
                $this->refuse("{$subscription->number} renews by itself: there is nothing to confirm.");
            }

            if ($subscription->renews()) {
                $this->refuse("{$subscription->number}'s next term is confirmed already.");
            }

            $term = $this->reckon->term($subscription);
            $how  = $confirmed ? trim((string) $data['confirmation']) : null;

            $this->subscriptions->update($subscription, [
                'renewed_term'         => $subscription->term_number,
                'renewed_by'           => $user->id,
                'renewed_at'           => now(),
                'renewal_confirmation' => $how,
                'updated_by'           => $user->id,
            ]);
            $this->events->record($subscription, CustomerSubscriptionEvent::RENEWAL_CONFIRMED, null, $term['renews_on'], ucfirst($this->nextWords($workspace, $subscription, $term)).'.'.($how ? " The customer confirmed it: {$how}." : ''), $user);

            return [$subscription, $term];
        });

        ActivityLogService::record('updated', "Confirmed the renewal of subscription {$subscription->number}: {$this->nextWords($workspace, $subscription, $term)}", $subscription, ['source' => 'api']);

        return $this->subscriptions->loadShown($subscription->refresh());
    }

    /** Under Renew Subscriptions: the renewal of its next term confirmed by hand withdrawn - it ends with its term. */
    public function withdraw(Workspace $workspace, int $id, User $user): CustomerSubscription
    {
        $this->subscriptions->findFor($workspace, $id, $this->access->locations()) ?? abort(404, 'Subscription not found.');

        [$subscription, $term] = DB::transaction(function () use ($workspace, $id, $user) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $id);

            $this->checkRunning($workspace, $subscription);

            if ($subscription->renewal === CustomerPlan::RENEWAL_AUTOMATIC || ! $subscription->renews()) {
                $this->refuse("{$subscription->number}'s next term is not confirmed.");
            }

            $term = $this->reckon->term($subscription);
            $this->checkNotInvoicedAhead($workspace, $subscription, $term);

            $this->subscriptions->update($subscription, ['renewed_term' => null, 'renewed_by' => null, 'renewed_at' => null, 'renewal_confirmation' => null, 'updated_by' => $user->id]);
            $this->events->record($subscription, CustomerSubscriptionEvent::RENEWAL_WITHDRAWN, null, $term['renews_on'], "It ends on {$this->day($workspace, $term['ends_on'])}, with its term.", $user);

            return [$subscription, $term];
        });

        ActivityLogService::record('updated', "Withdrew the renewal of subscription {$subscription->number}: it ends on {$this->day($workspace, $term['ends_on'])}, with its term", $subscription, ['source' => 'api']);

        return $this->subscriptions->loadShown($subscription->refresh());
    }

    /**
     * Under Renew Subscriptions: renewed otherwise from now on - by itself,
     * by hand, or not at all as its term ends. A renewal confirmed by hand
     * stays, unless it now renews by itself.
     */
    public function change(Workspace $workspace, int $id, User $user, string $renewal): CustomerSubscription
    {
        $this->subscriptions->findFor($workspace, $id, $this->access->locations()) ?? abort(404, 'Subscription not found.');

        [$subscription, $from] = DB::transaction(function () use ($workspace, $id, $user, $renewal) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $id);
            $from         = $subscription->renewal;

            $this->checkRunning($workspace, $subscription);

            if ($from === $renewal) {
                throw ValidationException::withMessages(['renewal' => 'It is renewed so already.']);
            }

            $automatic = $renewal === CustomerPlan::RENEWAL_AUTOMATIC;
            $term      = $this->reckon->term($subscription);

            // Not renewed any more: its next term must not be invoiced ahead.
            if (! $automatic && $from === CustomerPlan::RENEWAL_AUTOMATIC) {
                $this->checkNotInvoicedAhead($workspace, $subscription, $term);
            }

            $this->subscriptions->update($subscription, [
                'renewal'    => $renewal,
                'updated_by' => $user->id,
                ...($automatic ? ['renewed_term' => null, 'renewed_by' => null, 'renewed_at' => null, 'renewal_confirmation' => null] : []),
            ]);
            $this->events->record($subscription, CustomerSubscriptionEvent::RENEWAL_CHANGED, null, $this->today($workspace), CustomerPlan::RENEWAL_LABELS[$from].' to '.CustomerPlan::RENEWAL_LABELS[$renewal].'.', $user);

            return [$subscription, $from];
        });

        ActivityLogService::record('updated', "Changed the renewal of subscription {$subscription->number} from ".CustomerPlan::RENEWAL_LABELS[$from].' to '.CustomerPlan::RENEWAL_LABELS[$renewal], $subscription, ['source' => 'api']);

        return $this->subscriptions->loadShown($subscription->refresh());
    }

    /**
     * The schedule's, after the invoices and cancellations: each whose term
     * has ended by $today renewed or expired, and - so many days ahead - its
     * customer reminded. Returns how many of each.
     *
     * @return array{renewed: int, expired: int, told: int}
     */
    public function run(Workspace $workspace, string $today): array
    {
        $done = ['renewed' => 0, 'expired' => 0, 'told' => 0];

        foreach ($this->subscriptions->renewalsDue($workspace, $today) as $id) {
            try {
                $outcome = $this->turn($workspace, $id, $today);
                $outcome && $done[$outcome]++;
            } catch (Throwable $e) {
                report($e);
            }
        }

        $days = $this->settings->forWorkspace($workspace)->renewal_notice_days;

        if ($days > 0) {
            foreach ($this->subscriptions->renewalNoticesDue($workspace, $today, CarbonImmutable::parse($today)->addDays($days)->toDateString()) as $id) {
                try {
                    $this->tell($workspace, $id, $today, $days) && $done['told']++;
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }

        return $done;
    }

    /**
     * Its term ended by $today: renewed - as many terms as have ended - or
     * expired once its periods of it are invoiced. Returns which - none: its
     * renewal day not come, and kept, or it waits.
     */
    private function turn(Workspace $workspace, int $id, string $today): ?string
    {
        return DB::transaction(function () use ($workspace, $id, $today) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $id);
            $outcome      = null;

            // Paused, its term extended: its days move on by the days paused as it resumes - it waits till then.
            if (! $subscription?->hasTerm() || ! in_array($subscription->status, [CustomerSubscription::ACTIVE, CustomerSubscription::PAUSED], true)
                || ($subscription->isPaused() && $subscription->pause?->extendsTerm())) {
                return null;
            }

            for ($turns = 0; $turns < self::MOST_A_RUN; $turns++) {
                $term = $this->reckon->term($subscription);

                if ($term['renews_on'] > $today) {
                    $this->subscriptions->update($subscription, ['renews_on' => $term['renews_on']]);

                    return $outcome;
                }

                if ($subscription->renews()) {
                    $this->renewed($workspace, $subscription, $term);
                    $outcome = 'renewed';

                    continue;
                }

                // Its periods of its term invoiced first - one failed waits to be tried again.
                if ($subscription->next_invoice_date && $this->reckon->next($subscription)['starts_on'] < $term['renews_on']) {
                    return $outcome;
                }

                $this->expired($workspace, $subscription, $term);

                return 'expired';
            }

            return $outcome;
        });
    }

    /** Its next term begun as $term ended - by itself, or as confirmed by hand. */
    private function renewed(Workspace $workspace, CustomerSubscription $subscription, array $term): void
    {
        $how = $subscription->renewal === CustomerPlan::RENEWAL_AUTOMATIC
            ? 'by itself'
            : 'as confirmed by '.($subscription->renewer ? trim("{$subscription->renewer->first_name} {$subscription->renewer->last_name}") : 'someone no longer here');

        $this->subscriptions->update($subscription, [
            'term_number'   => $subscription->term_number + 1,
            'term_sequence' => $subscription->term_sequence + $subscription->term_periods,
            'renews_on'     => null,
        ]);

        $label = CustomerPlan::termLabel($subscription->term_periods, $subscription->interval_count, $subscription->interval_unit);
        $day   = $this->day($workspace, $term['renews_on']);

        $this->events->record($subscription, CustomerSubscriptionEvent::RENEWED, null, $term['renews_on'], "Term {$subscription->term_number}, {$label} from {$day}, renewed {$how}.", null);
        ActivityLogService::record('updated', "Renewed subscription {$subscription->number} for another {$label} from {$day} (term {$subscription->term_number}), {$how}", $subscription, ['source' => 'system']);
    }

    /** Expired as $term ended, not renewed: billed no more, and a change waiting for its next renewal cancelled. */
    private function expired(Workspace $workspace, CustomerSubscription $subscription, array $term): void
    {
        $from = $subscription->status; // Phase E2a: active, or paused - its pause kept as it was, never resumed
        $end  = $this->day($workspace, $term['ends_on']);
        $why  = $subscription->renewal === CustomerPlan::RENEWAL_FIXED_TERM ? 'its fixed term was not renewed' : 'it was not renewed';

        $this->subscriptions->update($subscription, [
            'status'            => CustomerSubscription::EXPIRED,
            'ended_at'          => now(),
            'ended_by'          => null,
            'end_reason'        => "Its term ended on {$end}: {$why}.",
            'next_invoice_date' => null,
            'renews_on'         => null,
        ]);

        $waiting = $this->changes->scheduledOf($subscription);

        if ($waiting !== null) {
            $this->changes->update($waiting, ['status' => CustomerSubscriptionChange::CANCELLED, 'cancelled_at' => now(), 'cancelled_by' => null]);
        }

        $this->events->record($subscription, CustomerSubscriptionEvent::EXPIRED, $from, $term['renews_on'], "Its term ended on {$end}: {$why}.", null);
        ActivityLogService::record('updated', "Subscription {$subscription->number}'s term ended on {$end} and it expired: {$why}", $subscription, ['source' => 'system']);
    }

    /**
     * Its renewal reminder, once a term: its customer e-mailed that it renews
     * - or ends - and when, or, with no address, the reminder kept as not
     * sent. An e-mail that cannot be queued is tried again on the next run.
     */
    private function tell(Workspace $workspace, int $id, string $today, int $days): bool
    {
        [$subscription, $term] = DB::transaction(function () use ($workspace, $id, $today, $days) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $id);

            if (! $subscription?->hasTerm() || ! in_array($subscription->status, [CustomerSubscription::ACTIVE, CustomerSubscription::PAUSED], true)
                || $subscription->renewal_notice_term === $subscription->term_number || ($subscription->isPaused() && $subscription->pause?->extendsTerm())) {
                return [null, null];
            }

            // As its days now fall: a pause may have moved its renewal on.
            $term = $this->reckon->term($subscription);

            if ($term['renews_on'] <= $today) {
                return [null, null];
            }

            if ($term['renews_on'] > CarbonImmutable::parse($today)->addDays($days)->toDateString()) {
                $this->subscriptions->update($subscription, ['renews_on' => $term['renews_on']]);

                return [null, null];
            }

            $this->subscriptions->update($subscription, [
                'renewal_notice_term' => $subscription->term_number,
                'renewal_notice'      => filled($subscription->contact?->email) ? CustomerSubscription::NOTICE_EMAILED : CustomerSubscription::NOTICE_NO_EMAIL,
                'renewal_notice_at'   => now(),
            ]);

            return [$subscription, $term];
        });

        if ($subscription === null) {
            return false;
        }

        $name    = $subscription->contact?->name;
        $renews  = $subscription->renews();
        $subject = $renews
            ? "Your subscription {$subscription->number} renews on {$this->day($workspace, $term['renews_on'])}"
            : "Your subscription {$subscription->number} ends on {$this->day($workspace, $term['ends_on'])}";
        $what    = $renews ? "renews on {$this->day($workspace, $term['renews_on'])}" : "ends on {$this->day($workspace, $term['ends_on'])}";

        if ($subscription->renewal_notice === CustomerSubscription::NOTICE_NO_EMAIL) {
            ActivityLogService::record('updated', "Could not tell {$name} that subscription {$subscription->number} {$what}: they have no e-mail address", $subscription, ['source' => 'system']);

            return true;
        }

        try {
            $setting = $this->emailSettings->forWorkspace($workspace);
            $sender  = $this->emailSettingService->senderName($workspace, $setting);

            Mail::to($subscription->contact->email)->queue(new RecordMail($subject, $this->noticeText($workspace, $subscription, $term, $sender), $sender, $this->emailSettingService->replyTo($workspace, $setting), []));
        } catch (Throwable $e) {
            report($e);
            $this->subscriptions->update($subscription, ['renewal_notice_term' => null, 'renewal_notice' => null, 'renewal_notice_at' => null]);

            return false;
        }

        ActivityLogService::record('updated', "E-mailed {$name} that subscription {$subscription->number} {$what}", $subscription, ['source' => 'system']);

        return true;
    }

    /** The reminder's words: it renews for another term, billed as now - or it ends, and how to go on with it. */
    private function noticeText(Workspace $workspace, CustomerSubscription $subscription, array $term, string $sender): string
    {
        $label   = CustomerPlan::termLabel($subscription->term_periods, $subscription->interval_count, $subscription->interval_unit);
        $what    = "Your subscription {$subscription->number} to {$subscription->plan?->name}";
        $billed  = "billed {$subscription->currency} ".number_format((float) $subscription->amount, 2).' '.lcfirst(CustomerPlan::intervalLabel($subscription->interval_count, $subscription->interval_unit)).', before tax';
        $renewal = $this->day($workspace, $term['renews_on']);
        $end     = $this->day($workspace, $term['ends_on']);

        $body = match (true) {
            $subscription->renewal === CustomerPlan::RENEWAL_AUTOMATIC => "{$what} renews on {$renewal} for another {$label}, {$billed}. To stop it renewing, reply to this e-mail before then.",
            $subscription->renews()                                    => "{$what} renews on {$renewal} for another {$label}, as confirmed, {$billed}.",
            $subscription->renewal === CustomerPlan::RENEWAL_MANUAL    => "{$what} ends on {$end}, with its term, unless it is renewed. To renew it for another {$label}, reply to this e-mail.",
            default                                                    => "{$what} ends on {$end}, as its fixed term ends. To go on with it, reply to this e-mail.",
        };

        return "Dear {$subscription->contact?->name},\n\n{$body}\n\n{$sender}";
    }

    /** Refused unless it runs term by term: active or paused, with a term, its cancellation not scheduled. */
    private function checkRunning(Workspace $workspace, CustomerSubscription $subscription): void
    {
        $why = match (true) {
            $subscription->isCancelling() => "{$subscription->number} is to be cancelled on {$this->day($workspace, $subscription->cancels_on->toDateString())}: it is not renewed. Keep it first.",
            $subscription->hasEnded()     => "{$subscription->number} has ended: it is kept as it was.",
            $subscription->isTrialing()   => "{$subscription->number} is in its trial: its term begins as its trial ends.",
            $subscription->isDraft()      => "{$subscription->number} is a draft: choose its renewal on its form.",
            ! $subscription->hasTerm()    => "{$subscription->number} has no term: it runs until it is cancelled.",
            default                       => null,
        };

        if ($why !== null) {
            $this->refuse($why);
        }
    }

    /** Refused once the first period of its next term is invoiced - ahead of its day, by hand: it is renewed. */
    private function checkNotInvoicedAhead(Workspace $workspace, CustomerSubscription $subscription, array $term): void
    {
        $first = $this->periods->findBySequence($subscription, $subscription->term_sequence + $subscription->term_periods);

        if ($first !== null && ! in_array($first->status, [CustomerSubscriptionPeriod::FAILED, CustomerSubscriptionPeriod::PAUSED], true)) {
            $this->refuse("Its next term is invoiced from {$this->day($workspace, $term['renews_on'])} already: it renews. Void that invoice first.");
        }
    }

    /** "term 2, 12 months from 1 Jan 2028" */
    private function nextWords(Workspace $workspace, CustomerSubscription $subscription, array $term): string
    {
        return 'term '.($subscription->term_number + 1).', '.CustomerPlan::termLabel($subscription->term_periods, $subscription->interval_count, $subscription->interval_unit)
            ." from {$this->day($workspace, $term['renews_on'])}";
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
