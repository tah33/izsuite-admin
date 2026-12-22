<?php

namespace App\Services\Api\Marketing;

use App\Models\User\MarketingEngagement;
use App\Models\User\MarketingJourney;
use App\Models\User\MarketingJourneyEnrolment;
use App\Models\User\MarketingJourneyStep;
use App\Models\User\MarketingSuppression;
use App\Repositories\User\MarketingJourneyEnrolmentRepository;
use App\Repositories\User\MarketingSuppressionRepository;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Doc 21 Phase E1: contacts moved on through a journey's steps (21.19). Before
 * each step they leave it - on the suppression list, unsubscribed among
 * them; once they meet its exit condition; their contact gone; from Phase
 * E3a, their cart or subscription gone - and at a condition they do not
 * meet. An e-mail goes on once dealt with, a wait holds them, and after
 * the last step they have finished it. Phase G4c: a coupon or reward is
 * given and the step left at once - never twice. Phase I2a: feedback asked
 * for, or reminded of, and gone on from; they may leave once they give it.
 */
class MarketingJourneyProgress
{
    public function __construct(
        protected MarketingJourneyEnrolmentRepository $enrolments,
        protected MarketingSuppressionRepository $suppressions,
        protected MarketingJourneyEmails $emails,
        protected MarketingJourneySubjects $subjects,
        protected MarketingJourneyRewards $rewards,
        protected MarketingJourneyFeedback $feedback,
    ) {}

    /** $due - enrolments of $journey whose step is due - each moved on as far as it goes now. */
    public function advance(MarketingJourney $journey, Collection $due): void
    {
        if ($due->isEmpty()) {
            return;
        }

        $context = $this->emails->context($journey->workspace);
        $steps   = $journey->steps->keyBy('position');

        foreach ($due as $enrolment) {
            $this->take($journey, $steps, $enrolment, $context);
        }
    }

    /** $enrolment moved on: step by step, until one holds them, they leave, or they finish. */
    private function take(MarketingJourney $journey, Collection $steps, MarketingJourneyEnrolment $enrolment, array &$context): void
    {
        for ($taken = 0; $taken <= MarketingJourney::MAX_STEPS; $taken++) {
            if ($reason = $this->leaving($journey, $enrolment)) {
                $this->finish($enrolment, MarketingJourneyEnrolment::EXITED, $reason);

                return;
            }

            $step = $steps->get($enrolment->position);

            if ($step === null) {
                $this->finish($enrolment, MarketingJourneyEnrolment::COMPLETED);

                return;
            }

            $until = match ($step->kind) {
                MarketingJourneyStep::EMAIL    => $this->emails->send($journey, $step, $enrolment, $context),
                MarketingJourneyStep::FEEDBACK => $this->feedback->take($journey, $step, $enrolment, $context),
                default                        => null,
            };

            if ($until !== null) {
                $this->enrolments->update($enrolment, ['next_run_at' => $until]);

                return;
            }

            if ($step->kind === MarketingJourneyStep::WAIT) {
                $this->enrolments->update($enrolment, ['position' => $step->position + 1, 'next_run_at' => now()->addHours($step->waitHours())]);

                return;
            }

            if ($step->kind === MarketingJourneyStep::REWARD) {
                DB::transaction(function () use ($journey, $step, $enrolment, $context) {
                    $this->rewards->give($journey, $step, $enrolment, $context['today']);
                    $this->enrolments->update($enrolment, ['position' => $step->position + 1, 'next_run_at' => now()]);
                });

                continue;
            }

            if ($step->kind === MarketingJourneyStep::CONDITION && ! $this->met($journey, $step, $enrolment)) {
                $this->finish($enrolment, MarketingJourneyEnrolment::EXITED, MarketingJourneyEnrolment::CONDITION_NOT_MET);

                return;
            }

            $this->enrolments->update($enrolment, ['position' => $step->position + 1, 'next_run_at' => now()]);
        }
    }

    /** Why $enrolment's contact leaves $journey now, if they do. */
    private function leaving(MarketingJourney $journey, MarketingJourneyEnrolment $enrolment): ?string
    {
        $contact = $enrolment->contact;

        if ($contact === null || ! $contact->is_active || $contact->merged_into_id !== null) {
            return MarketingJourneyEnrolment::CONTACT_REMOVED;
        }

        $address = MarketingSuppression::normalize('email', $contact->email);
        $entry   = $address === null ? null : $this->suppressions->standing($journey->workspace, 'email', $address, null);

        if ($entry !== null) {
            return $entry->reason === 'unsubscribed' ? MarketingJourneyEnrolment::UNSUBSCRIBED : MarketingJourneyEnrolment::SUPPRESSED;
        }

        // Phase E3a: their cart ordered or expired, their subscription ended.
        if ($reason = $this->subjects->leaving($journey, $enrolment)) {
            return $reason;
        }

        if ($journey->exit_condition === MarketingJourney::EXIT_PURCHASE && $this->enrolments->purchasedSince($journey->workspace_id, $contact->id, $enrolment->entered_at)) {
            return MarketingJourneyEnrolment::EXIT_CONDITION;
        }

        if ($journey->exit_condition === MarketingJourney::EXIT_FEEDBACK && $this->feedback->answered($journey, $enrolment)) {
            return MarketingJourneyEnrolment::EXIT_CONDITION;
        }

        return null;
    }

    /** Whether $enrolment's contact meets condition $step. */
    private function met(MarketingJourney $journey, MarketingJourneyStep $step, MarketingJourneyEnrolment $enrolment): bool
    {
        return match ($step->condition) {
            MarketingJourneyStep::OPENED, MarketingJourneyStep::CLICKED => $this->engaged($enrolment, $step->condition === MarketingJourneyStep::CLICKED
                ? [MarketingEngagement::CLICK]
                : [MarketingEngagement::OPEN, MarketingEngagement::CLICK]),
            MarketingJourneyStep::PURCHASED => $this->enrolments->purchasedSince($journey->workspace_id, $enrolment->contact_id, $enrolment->entered_at),
            MarketingJourneyStep::IN_GROUP  => $step->customer_group_id !== null && $this->enrolments->inGroup($step->customer_group_id, $enrolment->contact_id),
            MarketingJourneyStep::HAS_TAG   => collect($enrolment->contact->tags ?? [])->contains(fn ($tag) => mb_strtolower(trim((string) $tag)) === mb_strtolower((string) $step->tag)),
            MarketingJourneyStep::ANSWERED  => $this->feedback->answered($journey, $enrolment),
            default                         => false,
        };
    }

    /** Whether the last e-mail $enrolment's contact was sent in it - a click opening it too - had an engagement of $types. */
    private function engaged(MarketingJourneyEnrolment $enrolment, array $types): bool
    {
        $email = $this->enrolments->lastEmail($enrolment->id);

        return $email !== null && $this->enrolments->engaged($email->id, $types);
    }

    /** $enrolment done: $status, for $reason. */
    private function finish(MarketingJourneyEnrolment $enrolment, string $status, ?string $reason = null): void
    {
        $this->enrolments->update($enrolment, ['status' => $status, 'exit_reason' => $reason, 'finished_at' => now(), 'next_run_at' => null]);
    }
}
