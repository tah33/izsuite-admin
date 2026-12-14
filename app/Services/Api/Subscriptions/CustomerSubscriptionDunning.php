<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionSetting;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerSubscriptionDunningRepository;
use App\Repositories\User\CustomerSubscriptionSettingRepository;
use App\Services\Api\Sales\DocumentEmailService;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Dunning on the hourly run (Doc 20 Phase G2a, 20.27), after the day's
 * invoices are made:
 *
 * - Reminders: an invoice of a running subscription - active, paused, or
 *   its cancellation to come - overdue is e-mailed to its customer on each
 *   of Settings' reminder days after its due day (1, 7 and 14), as the
 *   business's own Reminder e-mail (Settings → Email), sent by no one, as
 *   Sales sends one by hand. Once each: a reminder had since its latest
 *   reminder day - by hand, or by this - is not sent again. One missed, the
 *   schedule not running that day, is made up for within 3 days, never
 *   later, nor one of an earlier day: an invoice long overdue as reminders
 *   are first set, or as this is put on a server, is not reminded for days
 *   long past. A combined invoice, once.

 * - Past Due: an active subscription with an invoice overdue
 *   (CustomerSubscriptionStanding); no longer once none is.
 * - Phase G2b: the business's rules - Past Due so many days, suspended;
 *   so many more, cancelled (CustomerSubscriptionSuspension). Suspended, it
 *   is reinstated once none is overdue.
 */
class CustomerSubscriptionDunning
{
    /** The days a missed reminder day is made up for: no later. */
    private const MADE_UP_WITHIN = 3;

    public function __construct(
        protected CustomerSubscriptionDunningRepository $dunning,
        protected CustomerSubscriptionSettingRepository $settings,
        protected CustomerSubscriptionStanding $standing,
        protected CustomerSubscriptionSuspension $suspension,
        protected DocumentEmailService $emails,
        protected BusinessCalendar $calendar,
    ) {}

    /** The businesses with an invoice of a running subscription overdue on $day, or a subscription Past Due. */
    public function workspaceIds(string $day): array
    {
        return $this->dunning->workspaceIds($day);
    }

    /** $day: the business's, as the hourly run has it. */
    public function run(Workspace $workspace, string $day): void
    {
        $settings = $this->settings->forWorkspace($workspace);

        $this->remind($workspace, $settings->reminderDays(), $day);

        foreach ($this->dunning->becomingPastDue($workspace, $day) as $subscription) {
            $invoice = $this->dunning->oldestOverdueOf($subscription, $day);

            if ($invoice) {
                $this->standing->markPastDue($workspace, $subscription, $invoice, $day);
            }
        }

        // Its overdue invoice credited or voided since - a payment clears it as it is made; (Phase G2b) suspended, it is reinstated.
        foreach ($this->dunning->pastDue($workspace) as $subscription) {
            if (! $this->dunning->oldestOverdueOf($subscription, $day)) {
                $this->standing->clear($workspace, $subscription, $day, null);
            }
        }

        $this->enforce($workspace, $settings, $day);
    }

    /** Phase G2b: the business's rules - Past Due so many days, suspended; so many more, cancelled. */
    private function enforce(Workspace $workspace, CustomerSubscriptionSetting $settings, string $day): void
    {
        $suspendAfter = $settings->suspend_after_days;
        $cancelAfter  = $settings->cancel_after_days;

        if ($suspendAfter === null && $cancelAfter === null) {
            return;
        }

        foreach ($this->dunning->dunned($workspace) as $subscription) {
            $invoice = $this->dunning->oldestOverdueOf($subscription, $day);
            // Its first day Past Due is its first: the day after its invoice's due day.
            $days = $subscription->past_due_on === null ? 0 : (int) round(CarbonImmutable::parse($subscription->past_due_on->toDateString())->diffInDays(CarbonImmutable::parse($day))) + 1;

            // One subscription's trouble never stops the others'.
            try {
                if ($invoice !== null && $cancelAfter !== null && $days >= $cancelAfter) {
                    $this->suspension->cancel($workspace, $subscription, $invoice, $days, $day);
                } elseif ($invoice !== null && $suspendAfter !== null && $days >= $suspendAfter && $subscription->status === CustomerSubscription::ACTIVE) {
                    $this->suspension->suspend($workspace, $subscription, $invoice, $days, $day);
                }
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    private function remind(Workspace $workspace, array $days, string $day): void
    {
        if (! $days) {
            return;
        }

        $zone = $this->calendar->timezone($workspace);

        foreach ($this->dunning->overdueInvoices($workspace, $day) as $invoice) {
            $due  = substr((string) $invoice->due_date, 0, 10);
            $late = (int) round(CarbonImmutable::parse($due)->diffInDays(CarbonImmutable::parse($day)));
            $step = collect($days)->filter(fn (int $after) => $after <= $late)->max();

            // Its first reminder day still to come; its latest long past; or a reminder had since it - from that day's start, the business's.
            if ($step === null || $late - $step > self::MADE_UP_WITHIN || $this->dunning->remindedSince($invoice, CarbonImmutable::parse($due, $zone)->startOfDay()->addDays($step)->utc())) {
                continue;
            }

            // One invoice's trouble never stops the others'.
            try {
                $to = $this->emails->remindAutomatically($workspace, $invoice);
            } catch (Throwable $e) {
                report($e);

                continue;
            }

            if ($to !== null) {
                ActivityLogService::record('updated', "Sent a payment reminder for invoice {$invoice->number} to {$to}: {$late} day".($late === 1 ? '' : 's').' overdue', $invoice, ['source' => 'system']);
            }
        }
    }
}
