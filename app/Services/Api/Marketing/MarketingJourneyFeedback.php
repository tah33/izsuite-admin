<?php

namespace App\Services\Api\Marketing;

use App\Models\User\FeedbackRequest;
use App\Models\User\MarketingJourney;
use App\Models\User\MarketingJourneyEnrolment;
use App\Models\User\MarketingJourneyStep;
use App\Models\User\MarketingSuppression;
use App\Repositories\User\FeedbackRequestRepository;
use App\Repositories\User\MarketingJourneyEnrolmentRepository;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * Doc 21 Phase I2a: a journey's Ask for Feedback step (21.19, 21.29). It asks
 * its contact, with one of the business's feedback templates, about what
 * entered them - the sale, or the subscription - or about the business in
 * general: a request like one asked by hand, keeping to what the contact
 * said about being asked, and asking about each thing once. A journey on
 * Customer Feedback Request reminds them instead: the request that entered
 * them goes again, a day after it last went at the soonest and three times
 * at most. Neither goes in the quiet hours, nor to those the frequency cap
 * holds back, as the journey's own e-mails do not. One not to be asked goes
 * on to the next step.
 */
class MarketingJourneyFeedback
{
    public function __construct(
        protected FeedbackRequestService $asking,
        protected FeedbackRequestRepository $requests,
        protected FeedbackSubjects $subjects,
        protected MarketingJourneyEnrolmentRepository $enrolments,
        protected MarketingSendingControls $controls,
    ) {}

    /** $step taken for $enrolment's contact - asked, reminded or passed by: null, to go on - or when to try again. */
    public function take(MarketingJourney $journey, MarketingJourneyStep $step, MarketingJourneyEnrolment $enrolment, array $context): ?CarbonInterface
    {
        $address = MarketingSuppression::normalize('email', $enrolment->contact->email);
        $request = $journey->reminds() ? $this->requests->findToSend((int) $enrolment->subject_id) : null;

        if ($address === null || ($journey->reminds() && ! ($request?->takesAnswer() && $request->canSendAgain()))) {
            return null;
        }

        if ($request?->againFrom()?->isFuture()) {
            return $request->againFrom();
        }

        if ($end = $this->controls->quietEnd($context['controls'], now())) {
            return $end;
        }

        if ($this->controls->capped($journey->workspace, $context['controls'], $address)) {
            return null;
        }

        if ($request !== null) {
            $this->asking->remind($request);
        } elseif ($step->feedbackTemplate?->is_active && ($asked = $this->about($journey, $enrolment)) !== null) {
            $this->asking->askFrom($journey->workspace, $enrolment, $step->feedbackTemplate, [...$asked, 'location_id' => $asked['location_id'] ?? $journey->location_id]);
        }

        return null;
    }

    /** Whether $enrolment's contact answered - with a name or without - the request that entered them, or one the journey asked. */
    public function answered(MarketingJourney $journey, MarketingJourneyEnrolment $enrolment): bool
    {
        return $journey->reminds()
            ? $this->requests->findToSend((int) $enrolment->subject_id)?->status === FeedbackRequest::ANSWERED
            : $this->requests->answeredIn($enrolment);
    }

    /** What $enrolment's contact is asked about: what entered them - null once it can no longer be - or the business, for a trigger about no record. */
    private function about(MarketingJourney $journey, MarketingJourneyEnrolment $enrolment): ?array
    {
        [$about, $type, $id] = match ($journey->trigger) {
            MarketingJourney::COMPLETED_PURCHASE => [FeedbackRequest::SALE, 'invoice', (int) Str::after($enrolment->event_key, 'invoice:')],
            MarketingJourney::FIRST_PURCHASE     => [FeedbackRequest::SALE, 'invoice', $this->enrolments->firstInvoice($journey->workspace_id, $enrolment->contact_id)],
            MarketingJourney::TRIAL_ENDING,
            MarketingJourney::SUBSCRIPTION_RENEWAL => [FeedbackRequest::SUBSCRIPTION, 'subscription', $enrolment->subject_id],
            default                              => [FeedbackRequest::BUSINESS, null, null],
        };

        return $this->subjects->forJourney($journey->workspace, $enrolment->contact, $about, $type, $id);
    }
}
