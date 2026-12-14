<?php

namespace App\Services\Api\Subscriptions;

use App\Mail\RecordMail;
use App\Models\User\CustomerPlan;
use App\Models\User\CustomerPlanVersion;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionChange as Change;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerPlanRepository;
use App\Repositories\User\CustomerSubscriptionChangeRepository;
use App\Repositories\User\CustomerSubscriptionRepository;
use App\Repositories\User\CustomerSubscriptionSettingRepository;
use App\Repositories\User\EmailSettingRepository;
use App\Services\Api\Documents\EmailSettingService;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\WorkspaceAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * A plan's new prices applied to its subscriptions on an earlier version
 * (Doc 20 section 20.19 - Phase E4a), under Manage Pricing: each kept on its
 * price until then ("Keep Existing Price" is doing nothing), or moved to its
 * plan's current version as a billing period begins - at its next renewal,
 * or from a day chosen - each its own price change (kind price), one at a
 * time waiting as its other changes, worked out by
 * CustomerSubscriptionPriceChangeQuote, shown first (preview) and again as
 * it is made, in one transaction.
 *
 * Its customer is told as it is scheduled - e-mailed, at least the days of
 * Settings → Customer Subscriptions' notice ahead - and, where asked (Request
 * Customer Acceptance), asked to accept it: a member records their answer.
 * Declined, it ends so; not accepted by its day, it lapses as its period
 * begins (CustomerSubscriptionChanges::applyDue). Nothing is prorated, and
 * no invoice issued changes.
 */
class CustomerSubscriptionPriceChanges
{
    use RefusesConflicts;

    public function __construct(
        protected CustomerPlanRepository $plans,
        protected CustomerSubscriptionRepository $subscriptions,
        protected CustomerSubscriptionChangeRepository $changeRows,
        protected CustomerSubscriptionSettingRepository $settings,
        protected CustomerSubscriptionPriceChangeQuote $quotes,
        protected EmailSettingRepository $emailSettings,
        protected EmailSettingService $emailSettingService,
        protected BusinessCalendar $calendar,
        protected WorkspaceAccess $access,
    ) {}

    /**
     * The plan's subscriptions on an earlier version, at the member's
     * locations, each with what its price change would come to at its next
     * renewal - or why it is not offered - and the days it is told ahead.
     *
     * @return array{plan: CustomerPlan, version: ?CustomerPlanVersion, notice_days: int, earliest: string, rows: list<array{0: CustomerSubscription, 1: array}>}
     */
    public function candidates(Workspace $workspace, int $planId): array
    {
        $plan    = $this->plans->findFor($workspace, $planId) ?? abort(404, 'Plan not found.');
        $version = $this->plans->latestVersion($plan);
        $days    = $this->noticeDays($workspace);
        $from    = $this->earliest($workspace, $days);
        $rows    = $version === null ? [] : $this->subscriptions->onEarlierVersions($workspace, $plan, $this->access->locations())
            ->map(fn (CustomerSubscription $subscription) => [$subscription, $this->quotes->quote($workspace, $subscription, $version, $from)])
            ->all();

        return ['plan' => $plan, 'version' => $version, 'notice_days' => $days, 'earliest' => $from, 'rows' => $rows];
    }

    /**
     * What $data (CustomerPlanPriceChangeRequest) would come to: each
     * subscription's day and price - refused, with why, where one is not
     * offered. Nothing kept.
     *
     * @return array{plan: CustomerPlan, version: CustomerPlanVersion, needs_answer: bool, rows: list<array{0: CustomerSubscription, 1: array}>}
     */
    public function preview(Workspace $workspace, int $planId, array $data): array
    {
        [$plan, $version, $from] = $this->asked($workspace, $planId, $data);
        $rows                    = [];

        foreach ($this->chosen($workspace, $plan, $data) as $subscription) {
            $rows[] = [$subscription, $this->offered($subscription, $this->quotes->quote($workspace, $subscription, $version, $from))];
        }

        // A preview changes nothing: no entry - nor LogApiWriteActivity's generic one for its POST.
        ActivityLogService::skipForThisRequest();

        return ['plan' => $plan, 'version' => $version, 'needs_answer' => (bool) ($data['needs_answer'] ?? false), 'rows' => $rows];
    }

    /**
     * $data made: each subscription's price change scheduled - worked out
     * again, each held - then each customer told, and logged. Returns the
     * changes made, with their subscriptions, and the plan's list as it then
     * is (candidates).
     *
     * @return array{made: list<array{0: CustomerSubscription, 1: Change}>, candidates: array}
     */
    public function make(Workspace $workspace, int $planId, User $user, array $data): array
    {
        [$plan, $version, $from] = $this->asked($workspace, $planId, $data);
        $ids                     = $this->chosen($workspace, $plan, $data)->pluck('id')->sort()->values()->all();

        $made = DB::transaction(function () use ($workspace, $plan, $version, $from, $ids, $user, $data) {
            $made = [];

            foreach ($ids as $id) {
                $subscription = $this->subscriptions->lockForBilling($workspace, $id);

                // Moved to another plan since it was chosen: not this plan's new price.
                if ((int) $subscription->customer_plan_id !== $plan->id) {
                    $this->refuse("{$subscription->number} is no longer on {$plan->name}: open its list again.");
                }

                $quote = $this->offered($subscription, $this->quotes->quote($workspace, $subscription, $version, $from));
                $made[]       = [$subscription, $this->changeRows->create($subscription, [
                    'number'              => $this->changeRows->nextNumberOf($subscription),
                    'kind'                => Change::KIND_PRICE,
                    'status'              => Change::SCHEDULED,
                    'effective'           => $data['effective'],
                    'effective_on'        => $quote['effective_on'],
                    'proration'           => $subscription->proration,
                    'from_plan_id'        => $plan->id,
                    'from_plan_version'   => (int) $subscription->plan_version,
                    'to_plan_id'          => $plan->id,
                    'to_plan_version'     => $version->version,
                    'direction'           => CustomerSubscriptionPlanChangeQuote::direction($quote['from_amount'], $quote['amount']),
                    'from_amount'         => $quote['from_amount'],
                    'to_amount'           => $quote['amount'],
                    // Billed as it is, both sides: a price change keeps how it is billed.
                    'from_interval_count' => $subscription->interval_count,
                    'from_interval_unit'  => $subscription->interval_unit,
                    'from_timing'         => $subscription->timing,
                    'to_interval_count'   => $subscription->interval_count,
                    'to_interval_unit'    => $subscription->interval_unit,
                    'to_timing'           => $subscription->timing,
                    'lines'               => $quote['lines'],
                    'note'                => trim((string) ($data['note'] ?? '')) ?: null,
                    'needs_answer'        => (bool) ($data['needs_answer'] ?? false),
                    'made_by'             => $user->id,
                ])];
            }

            return $made;
        });

        foreach ($made as [$subscription, $change]) {
            $this->tell($workspace, $plan, $subscription, $change);
        }

        return ['made' => $made, 'candidates' => $this->candidates($workspace, $planId)];
    }

    /**
     * Its customer's answer to its price change $changeId, recorded by $user
     * with how they gave it: accepted, it is made on its day; declined, it
     * ends so, its subscription kept on its price.
     *
     * @return array{0: CustomerSubscription, 1: Change}
     */
    public function answer(Workspace $workspace, int $id, int $changeId, User $user, array $data): array
    {
        $this->subscriptions->findFor($workspace, $id, $this->access->locations()) ?? abort(404, 'Subscription not found.');

        [$subscription, $change] = $this->recordAnswer($workspace, $id, $changeId, $data['answer'], trim((string) ($data['how'] ?? '')) ?: null, $user);

        $how = $change->answer_how ? ": {$change->answer_how}" : '';

        ActivityLogService::record('updated', $change->answer === Change::DECLINED
            ? "Recorded that the customer of subscription {$subscription->number} declined its new price (price change {$change->number}){$how} - it keeps its price"
            : "Recorded that the customer of subscription {$subscription->number} accepted its new price (price change {$change->number}), from {$this->day($workspace, $change->effective_on->toDateString())}{$how}", $subscription, ['source' => 'api']);

        return [$this->subscriptions->loadShown($subscription->refresh()), $change];
    }

    /**
     * Phase H2a: its customer's own answer to its price change $changeId,
     * from their portal - recorded as theirs, by no user, with how ($how).
     * Refused as an answer recorded by hand is, once it waits no more.
     *
     * @return array{0: CustomerSubscription, 1: Change}
     */
    public function answerByCustomer(Workspace $workspace, int $id, int $changeId, string $answer, string $how): array
    {
        return $this->recordAnswer($workspace, $id, $changeId, $answer, $how, null);
    }

    /**
     * $answer to price change $changeId of subscription $id, with how it was
     * given, recorded by $user - none: its customer, from their portal.
     *
     * @return array{0: CustomerSubscription, 1: Change}
     */
    private function recordAnswer(Workspace $workspace, int $id, int $changeId, string $answer, ?string $how, ?User $user): array
    {
        return DB::transaction(function () use ($workspace, $id, $changeId, $answer, $how, $user) {
            $subscription = $this->subscriptions->lockForBilling($workspace, $id);
            $change       = $this->changeRows->lockOf($subscription, $changeId) ?? abort(404, 'Change not found.');

            if (! $change->awaitsAnswer()) {
                $this->refuse(match (true) {
                    ! $change->isPriceChange() || ! $change->needs_answer => "Change {$change->number} does not ask its customer to accept it.",
                    $change->answer !== null                              => "Its customer's answer to price change {$change->number} is recorded already: {$change->answer}.",
                    default                                               => "Price change {$change->number} is not waiting for its day: it ".self::ended($change).' already.',
                });
            }

            $declined = $answer === Change::DECLINED;

            return [$subscription, $this->changeRows->update($change, [
                'answer'      => $answer,
                'answer_how'  => $how,
                'answered_by' => $user?->id,
                'answered_at' => now(),
                ...($declined ? ['status' => Change::DECLINED] : []),
            ])];
        });
    }

    /**
     * Refused while a price change waiting for its customer's answer takes
     * effect after $today, by its period from $startsOn: that period is
     * invoiced once they answer, or on its day.
     */
    public function checkAhead(Workspace $workspace, CustomerSubscription $subscription, string $startsOn, string $today): void
    {
        $change = $this->changeRows->scheduledOf($subscription);
        $on     = $change?->effective_on->toDateString();

        if ($change !== null && $change->awaitsAnswer() && $on > $today && $on <= $startsOn) {
            $this->refuse("{$subscription->number}'s new price from {$this->day($workspace, $on)} waits for its customer's answer: its period from {$this->day($workspace, $startsOn)} is invoiced once they answer, or on its day.");
        }
    }

    /** "was made", "was cancelled", "was declined" or "lapsed": how a change no longer waiting ended. */
    public static function ended(Change $change): string
    {
        return [Change::APPLIED => 'was made', Change::DECLINED => 'was declined', Change::LAPSED => 'lapsed'][$change->status] ?? 'was cancelled';
    }

    /**
     * The plan, its current version and the day each price change is asked
     * from: its notice days from today at its next renewal, or a day chosen
     * - no sooner, and within a year.
     *
     * @return array{0: CustomerPlan, 1: CustomerPlanVersion, 2: string}
     */
    private function asked(Workspace $workspace, int $planId, array $data): array
    {
        $plan    = $this->plans->findFor($workspace, $planId) ?? abort(404, 'Plan not found.');
        $version = $this->plans->latestVersion($plan) ?? $this->refuse("{$plan->name} has no version yet: it takes its first as it is first activated.");
        $days    = $this->noticeDays($workspace);
        $from    = $this->earliest($workspace, $days);

        if ($data['effective'] === Change::DATE) {
            $day    = (string) $data['effective_on'];
            $latest = CarbonImmutable::parse($this->today($workspace))->addYear()->toDateString();

            if ($day < $from || $day > $latest) {
                throw ValidationException::withMessages(['effective_on' => $day < $from
                    ? "Choose a day from {$this->day($workspace, $from)}: a new price is told {$days} days ahead at least (Settings → Customer Subscriptions)."
                    : "Choose a day within a year, by {$this->day($workspace, $latest)}."]);
            }

            $from = $day;
        }

        return [$plan, $version, $from];
    }

    /** The subscriptions $data names, on $plan at the member's locations - refused where one is not. */
    private function chosen(Workspace $workspace, CustomerPlan $plan, array $data): Collection
    {
        $ids    = array_values(array_unique(array_map('intval', $data['subscription_ids'])));
        $chosen = $this->subscriptions->onEarlierVersions($workspace, $plan, $this->access->locations(), $ids);

        if ($chosen->count() !== count($ids)) {
            throw ValidationException::withMessages(['subscription_ids' => "Choose subscriptions on {$plan->name}: one of them is not, or is no longer active. Open its list again."]);
        }

        return $chosen;
    }

    /** $quote, refused with why where $subscription's price change is not offered. */
    private function offered(CustomerSubscription $subscription, array $quote): array
    {
        if ($quote['why'] !== null) {
            $this->refuse("{$subscription->number}: {$quote['why']}");
        }

        return $quote;
    }

    /**
     * Its customer told of its price change: e-mailed when they have an
     * address - kept on the change as e-mailed, not (no address), or failed
     * - and logged.
     */
    private function tell(Workspace $workspace, CustomerPlan $plan, CustomerSubscription $subscription, Change $change): void
    {
        $email  = $subscription->contact?->email;
        $notice = Change::NOTICE_NO_EMAIL;

        if (filled($email)) {
            try {
                $setting = $this->emailSettings->forWorkspace($workspace);
                $sender  = $this->emailSettingService->senderName($workspace, $setting);

                Mail::to($email)->queue(new RecordMail(
                    "The price of your subscription {$subscription->number} changes from {$this->day($workspace, $change->effective_on->toDateString())}",
                    $this->noticeText($workspace, $plan, $subscription, $change, $sender),
                    $sender,
                    $this->emailSettingService->replyTo($workspace, $setting),
                    [],
                ));
                $notice = Change::NOTICE_EMAILED;
            } catch (Throwable $e) {
                report($e);
                $notice = Change::NOTICE_FAILED;
            }
        }

        $this->changeRows->update($change, ['notice' => $notice, 'notice_at' => now()]);

        $told = [
            Change::NOTICE_EMAILED  => 'e-mailed',
            Change::NOTICE_NO_EMAIL => 'not e-mailed: they have no e-mail address',
            Change::NOTICE_FAILED   => 'not e-mailed: the e-mail could not be sent',
        ][$notice];

        ActivityLogService::record('updated', "Scheduled a new price for subscription {$subscription->number} from {$this->day($workspace, $change->effective_on->toDateString())} (price change {$change->number}): {$plan->name} version {$change->from_plan_version} to {$change->to_plan_version}, {$this->money($subscription, $change->from_amount)} to {$this->money($subscription, $change->to_amount)} each period".($change->needs_answer ? ', its customer asked to accept it - ' : ' - its customer ').$told, $subscription, ['source' => 'api']);
    }

    /** The notice's words: what it bills each period now and from when, and - asked - to accept it. */
    private function noticeText(Workspace $workspace, CustomerPlan $plan, CustomerSubscription $subscription, Change $change, string $sender): string
    {
        $day   = $this->day($workspace, $change->effective_on->toDateString());
        $each  = lcfirst(CustomerPlan::intervalLabel((int) $subscription->interval_count, (string) $subscription->interval_unit));
        $then  = $change->needs_answer
            ? "We ask you to accept it first: please reply to this e-mail to say whether you do. Unless you accept it by {$day}, your subscription goes on at its present price."
            : 'It applies from then on: there is nothing you need to do.';

        return "Dear {$subscription->contact?->name},\n\n"
            ."The price of your subscription {$subscription->number} ({$plan->name}) changes from {$day}: from {$this->money($subscription, $change->from_amount)} to {$this->money($subscription, $change->to_amount)} {$each}, before tax. Invoices already issued do not change.\n\n"
            ."{$then}\n\n{$sender}";
    }

    private function noticeDays(Workspace $workspace): int
    {
        return (int) $this->settings->forWorkspace($workspace)->price_change_notice_days;
    }

    /** The first day a price change may take effect: its notice days from today. */
    private function earliest(Workspace $workspace, int $days): string
    {
        return CarbonImmutable::parse($this->today($workspace))->addDays($days)->toDateString();
    }

    private function money(CustomerSubscription $subscription, mixed $amount): string
    {
        return "{$subscription->currency} ".number_format((float) $amount, 2);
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
