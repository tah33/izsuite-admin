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
use App\Repositories\User\CustomerPlanRepository;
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
 * - Phase E4c: as a term renews, its price is kept - or, where its plan (or
 *   it) says so, its plan's current prices are taken: a price change of
 *   E4a's for that day, made by the schedule as its next term's first
 *   period begins - or is invoiced ahead - where that version changes its
 *   prices alone (priceDue). Its reminder, its Renew and its page say what
 *   its next term bills.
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
        protected CustomerPlanRepository $plans,
        protected CustomerSubscriptionPriceChangeQuote $priceQuotes,
    ) {}

    /**
     * Its term as its page shows it: how long, which, its days and the day
     * the next begins, whether it is renewed then - and, this term, who
     * confirmed its renewal by hand, and how its customer was reminded - and
     * whether a renewal by hand needs the customer's confirmation - and
     * (Phase E4c) what its next term bills, where it takes its plan's current
     * prices then. None: it has no term.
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
            'price'     => $this->renewalPrice($workspace, $subscription, $term),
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

        [$subscription, $term] = $this->confirm($workspace, $id, $confirmed ? trim((string) $data['confirmation']) : null, $user);

        ActivityLogService::record('updated', "Confirmed the renewal of subscription {$subscription->number}: {$this->nextWords($workspace, $subscription, $term)}", $subscription, ['source' => 'api']);

        return $this->subscriptions->loadShown($subscription->refresh());
    }

    /**
     * Phase H2a: its customer's own confirmation of its next term, from their
     * portal - recorded as theirs, by no user, with how ($how). Refused as a
     * renewal by hand is: one that renews by itself, or is confirmed already.
     *
     * @return array{0: CustomerSubscription, 1: array{starts_on: string, ends_on: string, renews_on: string}}
     */
    public function confirmByCustomer(Workspace $workspace, int $id, string $how): array
    {
        return $this->confirm($workspace, $id, $how, null);
    }

    /**
     * Subscription $id's next term confirmed by $user - none: its customer,
     * from their portal - with the customer's confirmation $how.
     *
     * @return array{0: CustomerSubscription, 1: array{starts_on: string, ends_on: string, renews_on: string}}
     */
    private function confirm(Workspace $workspace, int $id, ?string $how, ?User $user): array
    {
        return DB::transaction(function () use ($workspace, $id, $how, $user) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $id);

            $this->checkRunning($workspace, $subscription);

            if ($subscription->renewal === CustomerPlan::RENEWAL_AUTOMATIC) {
                $this->refuse("{$subscription->number} renews by itself: there is nothing to confirm.");
            }

            if ($subscription->renews()) {
                $this->refuse("{$subscription->number}'s next term is confirmed already.");
            }

            $term = $this->reckon->term($subscription);

            $this->subscriptions->update($subscription, [
                'renewed_term'         => $subscription->term_number,
                'renewed_by'           => $user?->id,
                'renewed_at'           => now(),
                'renewal_confirmation' => $how,
                'updated_by'           => $user?->id,
            ]);
            $this->events->record($subscription, CustomerSubscriptionEvent::RENEWAL_CONFIRMED, null, $term['renews_on'], ucfirst($this->nextWords($workspace, $subscription, $term)).'.'.($how ? " The customer confirmed it: {$how}." : ''), $user, byCustomer: $user === null);

            return [$subscription, $term];
        });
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
     * by hand, or not at all as its term ends - or (Phase E4c) its price at
     * renewal kept or its plan's current prices taken. A renewal confirmed by
     * hand stays, unless it now renews by itself. Returns it, and which of
     * the two changed.
     *
     * @return array{0: CustomerSubscription, 1: list<string>}
     */
    public function change(Workspace $workspace, int $id, User $user, array $data): array
    {
        $this->subscriptions->findFor($workspace, $id, $this->access->locations()) ?? abort(404, 'Subscription not found.');

        [$subscription, $from, $to, $changed] = DB::transaction(function () use ($workspace, $id, $user, $data) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $id);
            $from         = ['renewal' => $subscription->renewal, 'renewal_price' => $subscription->renewal_price];
            $to           = ['renewal' => $data['renewal'], 'renewal_price' => $data['renewal_price'] ?? $subscription->renewal_price];
            $changed      = array_keys(array_diff_assoc($to, $from));

            $this->checkRunning($workspace, $subscription);

            if ($changed === []) {
                throw ValidationException::withMessages(['renewal' => 'It is renewed so already.']);
            }

            $automatic = $to['renewal'] === CustomerPlan::RENEWAL_AUTOMATIC;
            $term      = $this->reckon->term($subscription);

            // Not renewed any more - or (E4c) priced otherwise at its renewal: its next term must not be invoiced ahead.
            $stops = ! $automatic && $from['renewal'] === CustomerPlan::RENEWAL_AUTOMATIC;

            if ($stops || in_array('renewal_price', $changed, true)) {
                $this->checkNotInvoicedAhead($workspace, $subscription, $term, $stops ? 'it renews' : 'it is billed as it was then');
            }

            $this->subscriptions->update($subscription, [
                ...$to,
                'updated_by' => $user->id,
                ...($automatic ? ['renewed_term' => null, 'renewed_by' => null, 'renewed_at' => null, 'renewal_confirmation' => null] : []),
            ]);
            $this->events->record($subscription, CustomerSubscriptionEvent::RENEWAL_CHANGED, null, $this->today($workspace), implode('; ', $this->changeWords($from, $to, $changed)).'.', $user);

            return [$subscription, $from, $to, $changed];
        });

        $renewal = CustomerPlan::RENEWAL_LABELS[$from['renewal']].' to '.CustomerPlan::RENEWAL_LABELS[$to['renewal']];
        $price   = CustomerPlan::RENEWAL_PRICE_LABELS[$from['renewal_price']].' to '.CustomerPlan::RENEWAL_PRICE_LABELS[$to['renewal_price']];

        ActivityLogService::record('updated', match ($changed) {
            ['renewal']       => "Changed the renewal of subscription {$subscription->number} from {$renewal}",
            ['renewal_price'] => "Changed the price at renewal of subscription {$subscription->number} from {$price}",
            default           => "Changed the renewal of subscription {$subscription->number} from {$renewal}, and its price at renewal from {$price}",
        }, $subscription, ['source' => 'api']);

        return [$this->subscriptions->loadShown($subscription->refresh()), $changed];
    }

    /** Phase E4c: what Change Renewal changed, a phrase each - "Automatic Renewal to Manual Renewal", "Price at Renewal: Keep Its Price to …". */
    private function changeWords(array $from, array $to, array $changed): array
    {
        return array_values(array_filter([
            in_array('renewal', $changed, true) ? CustomerPlan::RENEWAL_LABELS[$from['renewal']].' to '.CustomerPlan::RENEWAL_LABELS[$to['renewal']] : null,
            in_array('renewal_price', $changed, true) ? 'Price at Renewal: '.CustomerPlan::RENEWAL_PRICE_LABELS[$from['renewal_price']].' to '.CustomerPlan::RENEWAL_PRICE_LABELS[$to['renewal_price']] : null,
        ]));
    }

    /**
     * Phase E4c: as its next term's first period begins - $at, its day
     * come, just before its term renews (the renewals run after the
     * invoices), or invoiced ahead ($now) - one renewed taking its plan's
     * current prices at renewal given them: a price change of E4a's for that
     * day, made by the schedule, then made at once
     * (CustomerSubscriptionChanges::applyDue) - that period invoiced at them,
     * then or, in arrears, as it ends. None while another change waits,
     * where it is on its plan's current version, or where E4a would not
     * offer that version (it changes more than its prices; it is paused): it
     * keeps its price. A version made after that day waits for its next
     * renewal - never backdated.
     */
    public function priceDue(Workspace $workspace, CustomerSubscription $subscription, array $at, string $today, bool $now): void
    {
        if ($subscription->renewal_price !== CustomerPlan::RENEWAL_PRICE_CURRENT || ! $subscription->hasTerm() || ! $subscription->renews()
            || $at['kind'] !== CustomerSubscriptionPeriod::PERIOD || (int) $at['sequence'] !== $subscription->term_sequence + $subscription->term_periods
            || (! $now && $at['starts_on'] > $today) || $this->changes->scheduledOf($subscription) !== null) {
            return;
        }

        $version = $subscription->plan ? $this->plans->latestVersion($subscription->plan) : null;

        if ($version === null || $version->version <= (int) $subscription->plan_version) {
            return;
        }

        $quote = $this->priceQuotes->quote($workspace, $subscription, $version, $at['starts_on']);

        if ($quote['why'] !== null || $quote['effective_on'] !== $at['starts_on']) {
            return;
        }

        $change = $this->changes->create($subscription, [
            'number'              => $this->changes->nextNumberOf($subscription),
            'kind'                => CustomerSubscriptionChange::KIND_PRICE,
            'status'              => CustomerSubscriptionChange::SCHEDULED,
            'effective'           => CustomerSubscriptionChange::RENEWAL,
            'effective_on'        => $at['starts_on'],
            'proration'           => $subscription->proration,
            'from_plan_id'        => $subscription->customer_plan_id,
            'from_plan_version'   => (int) $subscription->plan_version,
            'to_plan_id'          => $subscription->customer_plan_id,
            'to_plan_version'     => $version->version,
            'direction'           => CustomerSubscriptionPlanChangeQuote::direction($quote['from_amount'], $quote['amount']),
            'from_amount'         => $quote['from_amount'],
            'to_amount'           => $quote['amount'],
            'from_interval_count' => $subscription->interval_count,
            'from_interval_unit'  => $subscription->interval_unit,
            'from_timing'         => $subscription->timing,
            'to_interval_count'   => $subscription->interval_count,
            'to_interval_unit'    => $subscription->interval_unit,
            'to_timing'           => $subscription->timing,
            'lines'               => $quote['lines'],
            'note'                => "Its plan's current prices, taken as its term renews.",
            // Its customer told in its renewal reminder - no notice of its own.
            'needs_answer'        => false,
            'made_by'             => null,
        ]);

        $money = fn ($amount) => "{$subscription->currency} ".number_format((float) $amount, 2);

        ActivityLogService::record('updated', "Subscription {$subscription->number} takes its plan's current prices as its term renews on {$this->day($workspace, $at['starts_on'])} (price change {$change->number}): {$subscription->plan->name} version {$subscription->plan_version} to {$version->version}, {$money($quote['from_amount'])} to {$money($quote['amount'])} each period", $subscription, ['source' => $now ? 'api' : 'system']);
    }

    /**
     * Phase E4c: what its next term bills each period, where it takes its
     * plan's current prices at renewal and that version is newer than its
     * own: from when (its renewal), the version and amount; or why it keeps
     * its own. None: it keeps its price, or is on its plan's current version.
     *
     * @return array{on: ?string, version: ?int, amount: ?string, why: ?string}|null
     */
    public function renewalPrice(Workspace $workspace, CustomerSubscription $subscription, array $term): ?array
    {
        $version = $subscription->renewal_price === CustomerPlan::RENEWAL_PRICE_CURRENT && $subscription->plan ? $this->plans->latestVersion($subscription->plan) : null;

        if ($version === null || $version->version <= (int) $subscription->plan_version) {
            return null;
        }

        $quote = $this->priceQuotes->quote($workspace, $subscription, $version, $term['renews_on'], true);

        return $quote['why'] !== null
            ? ['on' => null, 'version' => null, 'amount' => null, 'why' => $quote['why']]
            : ['on' => $quote['effective_on'], 'version' => $version->version, 'amount' => $quote['amount'], 'why' => null];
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
        $how = match (true) {
            $subscription->renewal === CustomerPlan::RENEWAL_AUTOMATIC => 'by itself',
            $subscription->renewer !== null                            => 'as confirmed by '.trim("{$subscription->renewer->first_name} {$subscription->renewer->last_name}"),
            // Phase H2a: by its customer from their portal - or as one since gone recorded it.
            $subscription->renewal_confirmation !== null               => 'as its customer confirmed it: '.lcfirst($subscription->renewal_confirmation),
            default                                                    => 'as confirmed by someone no longer here',
        };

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
        // Phase E4c: its next term at its plan's current prices, where it takes them then.
        $price   = $this->renewalPrice($workspace, $subscription, $term);
        $money   = fn ($amount) => "{$subscription->currency} ".number_format((float) $amount, 2);
        $each    = lcfirst(CustomerPlan::intervalLabel($subscription->interval_count, $subscription->interval_unit));
        $billed  = isset($price['amount'])
            ? "billed {$money($price['amount'])} {$each}, before tax - its plan's current prices, from {$money($subscription->amount)}"
            : "billed {$money($subscription->amount)} {$each}, before tax";
        $renewal = $this->day($workspace, $term['renews_on']);
        $end     = $this->day($workspace, $term['ends_on']);

        $body = match (true) {
            $subscription->renewal === CustomerPlan::RENEWAL_AUTOMATIC => "{$what} renews on {$renewal} for another {$label}, {$billed}. To stop it renewing, reply to this e-mail before then.",
            $subscription->renews()                                    => "{$what} renews on {$renewal} for another {$label}, as confirmed, {$billed}.",
            $subscription->renewal === CustomerPlan::RENEWAL_MANUAL    => "{$what} ends on {$end}, with its term, unless it is renewed. To renew it for another {$label}".(isset($price['amount']) ? ", {$billed}" : '').', reply to this e-mail.',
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
    private function checkNotInvoicedAhead(Workspace $workspace, CustomerSubscription $subscription, array $term, string $so = 'it renews'): void
    {
        $first = $this->periods->findBySequence($subscription, $subscription->term_sequence + $subscription->term_periods);

        if ($first !== null && ! in_array($first->status, [CustomerSubscriptionPeriod::FAILED, CustomerSubscriptionPeriod::PAUSED], true)) {
            $this->refuse("Its next term is invoiced from {$this->day($workspace, $term['renews_on'])} already: {$so}. Void that invoice first.");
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
