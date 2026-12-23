<?php

namespace App\Services\Api\Marketing;

use App\Jobs\RunMarketingJourney;
use App\Models\User\MarketingJourney;
use App\Models\User\MarketingJourneyEnrolment;
use App\Repositories\User\MarketingJourneyEnrolmentRepository;
use App\Repositories\User\MarketingJourneyRepository;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\Features;
use App\Services\User\Apps\WorkspaceApps;
use App\Support\FeatureCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Doc 21 Phase E1: the journeys run (21.19). Every quarter of an hour the
 * scheduler queues a run of each journey whose contacts move on; one run
 * at a time, it enters contacts on what happened since the last - an active
 * journey's, while Marketing is on - each event once, and a contact again
 * only once out of it, where re-entry is allowed; then moves on those whose
 * step is due, a batch at a time. Phase E3a: a journey on another app's
 * trigger waits while that app is off - no one entering it, those in it
 * waiting where they are.
 */
class MarketingJourneyRunner
{
    /** How long one run holds a journey. */
    public const LOCK_SECONDS = 600;

    /** How long an event is given to be saved before a run looks for it. */
    public const SETTLE_MINUTES = 2;

    /** The most days' events - birthdays, trials ending, renewals - one run enters, after the scheduler was away. */
    public const MAX_DAYS = 7;

    public function __construct(
        protected MarketingJourneyRepository $journeys,
        protected MarketingJourneyEnrolmentRepository $enrolments,
        protected MarketingJourneyProgress $progress,
        protected BusinessCalendar $calendar,
    ) {}

    /** The scheduler's run: a run of each journey whose contacts move on, queued; how many. */
    public function dispatchAll(): int
    {
        $ids = $this->journeys->running();

        foreach ($ids as $id) {
            RunMarketingJourney::dispatch($id);
        }

        return $ids->count();
    }

    /** The queue job's work: journey $id run, unless a run holds it; another queued while its due steps outnumber a batch. */
    public function run(int $id): void
    {
        $lock = Cache::lock("marketing-journey:{$id}", self::LOCK_SECONDS);

        if (! $lock->get()) {
            return;
        }

        try {
            $more = $this->runHeld($id);
        } finally {
            $lock->release();
        }

        if ($more) {
            RunMarketingJourney::dispatch($id)->delay(now()->addMinute());
        }
    }

    private function runHeld(int $id): bool
    {
        $journey = $this->journeys->forRun($id);

        if (! $journey || ! in_array($journey->status, MarketingJourney::RUNNING, true)) {
            return false;
        }

        $apps = WorkspaceApps::for($journey->workspace);

        if (! $apps->has('marketing') || (($app = $journey->triggerApp()) !== null && ! $apps->has($app))) {
            return false;
        }

        // Held back by izSuite: its contacts wait where they are.
        if (! Features::enabled(FeatureCatalog::JOURNEYS, $journey->workspace)) {
            return false;
        }

        if ($journey->status === MarketingJourney::ACTIVE) {
            $this->enter($journey);
        }

        $due = $this->enrolments->due($journey, MarketingJourneyEnrolment::BATCH);
        $this->progress->advance($journey, $due);

        return $due->count() === MarketingJourneyEnrolment::BATCH && $this->enrolments->hasDue($journey);
    }

    /**
     * $journey's trigger's events since it last looked - up to a moment ago,
     * for those still being saved - each entering its contact once; its look
     * moved on to the last it took.
     */
    private function enter(MarketingJourney $journey): void
    {
        $from  = CarbonImmutable::instance($journey->checked_until ?? now());
        $until = CarbonImmutable::now()->subMinutes(self::SETTLE_MINUTES);

        if ($until->lte($from)) {
            return;
        }

        $days   = (int) $journey->trigger_days;
        $events = match ($journey->trigger) {
            MarketingJourney::NEW_CONTACT          => $this->enrolments->newContacts($journey, $from, $until),
            MarketingJourney::FIRST_PURCHASE       => $this->enrolments->firstPurchases($journey, $from, $until),
            MarketingJourney::COMPLETED_PURCHASE   => $this->enrolments->completedPurchases($journey, $from, $until),
            MarketingJourney::BIRTHDAY             => $this->daily($journey, $from, $until, fn (CarbonImmutable $day, CarbonImmutable $at) => $this->enrolments->birthdays($journey, $day, $at)),
            MarketingJourney::NO_PURCHASE          => $days > 0 ? $this->enrolments->lapsed($journey, $from->subDays($days), $until->subDays($days), $days) : [],
            MarketingJourney::ABANDONED_CART       => $this->enrolments->abandonedCarts($journey, $from, $until),
            MarketingJourney::TRIAL_ENDING         => $this->daily($journey, $from, $until, fn (CarbonImmutable $day, CarbonImmutable $at) => $this->enrolments->trialsEnding($journey, $day->addDays($days), $at)),
            MarketingJourney::SUBSCRIPTION_RENEWAL => $this->daily($journey, $from, $until, fn (CarbonImmutable $day, CarbonImmutable $at) => $this->enrolments->renewals($journey, $day->addDays($days), $at)),
            MarketingJourney::LOYALTY_TIER_CHANGE  => $this->enrolments->tierChanges($journey, $from, $until),
            MarketingJourney::FEEDBACK_REQUEST     => $this->enrolments->feedbackRequests($journey, $from, $until),
            default                                => [],
        };

        $this->enrolments->enter($this->rows($journey, $events));

        // A run that took as many as it may goes on from the last it took.
        $full = count($events) >= MarketingJourneyEnrolmentRepository::EVENTS_PER_RUN;
        $this->journeys->update($journey, ['checked_until' => $full ? end($events)['at'] : $until]);
    }

    /**
     * The events of each day of the business's that began from $from to
     * $until - a week's at most: $found gives a day's, by that day (in the
     * business's time zone) and its start - the events' time.
     */
    private function daily(MarketingJourney $journey, CarbonImmutable $from, CarbonImmutable $until, callable $found): array
    {
        $zone   = $this->calendar->timezone($journey->workspace);
        $day    = $from->setTimezone($zone)->startOfDay()->addDay();
        $events = [];

        for ($taken = 0; $day->lte($until) && $taken < self::MAX_DAYS; $taken++, $day = $day->addDay()) {
            array_push($events, ...$found($day, $day->utc()));
        }

        return $events;
    }

    /** The enrolments $events make: each contact once, unless that event entered them already, or - re-entry allowed - while they are in it. */
    private function rows(MarketingJourney $journey, array $events): array
    {
        if ($events === []) {
            return [];
        }

        $theirs = $this->enrolments->ofContacts($journey, array_values(array_unique(array_column($events, 'contact_id'))))->groupBy('contact_id');
        $rows   = [];

        foreach ($events as $event) {
            $mine = $theirs->get($event['contact_id'], collect());

            if (isset($rows[$event['contact_id']]) || $mine->contains('event_key', $event['key'])) {
                continue;
            }

            if ($journey->allow_reentry ? $mine->contains('status', MarketingJourneyEnrolment::ACTIVE) : $mine->isNotEmpty()) {
                continue;
            }

            $rows[$event['contact_id']] = [
                'workspace_id' => $journey->workspace_id,
                'journey_id'   => $journey->id,
                'contact_id'   => $event['contact_id'],
                'event_key'    => $event['key'],
                'subject_id'   => $event['subject_id'] ?? null,
                'position'     => 1,
                'next_run_at'  => now(),
                'status'       => MarketingJourneyEnrolment::ACTIVE,
                'entered_at'   => now(),
                'created_at'   => now(),
                'updated_at'   => now(),
            ];
        }

        return array_values($rows);
    }
}
