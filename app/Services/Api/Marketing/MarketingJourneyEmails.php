<?php

namespace App\Services\Api\Marketing;

use App\Models\User\MarketingCampaign;
use App\Models\User\MarketingCampaignMessage;
use App\Models\User\MarketingJourney;
use App\Models\User\MarketingJourneyEnrolment;
use App\Models\User\MarketingJourneyStep;
use App\Models\User\MarketingSuppression;
use App\Models\User\Workspace;
use App\Repositories\User\MarketingJourneyEnrolmentRepository;
use App\Services\Shared\BusinessCalendar;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Doc 21 Phase E1: a journey's e-mail step (21.19), for one contact: taken
 * as a campaign's recipient is - Queued, or Skipped, lacking a variable -
 * through the step's own campaign, then sent as a campaign's e-mail is, its
 * consent checked first (21.19: before every promotional message). Within
 * the sending controls (21.18): it waits out the quiet hours and the daily
 * limit - a plan's month used up, until the next day - and the frequency
 * cap holds it back; a refused e-mail is tried again. Phase E3a: a journey
 * on another app's trigger shows its cart or subscription after the message
 * (MarketingJourneySubjects).
 */
class MarketingJourneyEmails
{
    public function __construct(
        protected MarketingJourneyEnrolmentRepository $enrolments,
        protected MarketingMessageDelivery $delivery,
        protected MarketingCampaignChecks $checks,
        protected MarketingEmailRenderer $renderer,
        protected MarketingSendingControls $controls,
        protected BusinessCalendar $calendar,
        protected MarketingJourneySubjects $subjects,
        protected MarketingJourneyRewards $rewards,
    ) {}

    /** What a run's e-mails share: the business's sending controls, the room they leave, its day and its default language. */
    public function context(Workspace $workspace): array
    {
        $controls = $this->controls->for($workspace);

        return [
            'controls' => $controls,
            'room'     => $this->controls->room($workspace, $controls),
            'today'    => $this->calendar->today($workspace)->toDateString(),
            'default'  => $this->checks->defaultLanguage($workspace),
            'senders'  => [],
        ];
    }

    /**
     * $journey's $step's e-mail for $enrolment's contact dealt with - sent,
     * skipped or failed: null, to go on - or when to try again: the quiet
     * hours' end, the next day, a refused e-mail's next try.
     */
    public function send(MarketingJourney $journey, MarketingJourneyStep $step, MarketingJourneyEnrolment $enrolment, array &$context): ?CarbonInterface
    {
        $workspace = $journey->workspace;
        $campaign  = $step->campaign;
        $contact  = $enrolment->contact;
        $address  = MarketingSuppression::normalize('email', $contact->email);

        // No e-mail to send them - nor an address to send it to: on.
        if ($campaign?->template === null || $address === null) {
            return null;
        }

        $message = $this->enrolments->email($campaign->id, $address, $enrolment->id);

        if ($message && $message->status !== MarketingCampaignMessage::QUEUED) {
            return null;
        }

        if ($message?->retry_at?->isFuture()) {
            return $message->retry_at;
        }

        if ($end = $this->controls->quietEnd($context['controls'], now())) {
            return $end;
        }

        if ($context['room']['month'] === 0 || $context['room']['day'] === 0) {
            return $this->controls->tomorrow($context['controls']);
        }

        $sender  = $context['senders'][$campaign->template->id] ??= $this->renderer->senderOf($workspace, $campaign->template)['name'];
        $message ??= $this->take($workspace, $campaign, $enrolment, $address, $sender, $context);

        if ($message->status !== MarketingCampaignMessage::QUEUED) {
            return null;
        }

        if ($this->delivery->deliver($workspace, $campaign, $message, $context['today'], $sender, $context['controls'], $this->subjects->block($workspace, $journey, $enrolment).$this->rewards->block($workspace, $enrolment, $context['today']))) {
            foreach (['day', 'month'] as $period) {
                if ($context['room'][$period] !== null) {
                    $context['room'][$period]--;
                }
            }
        }

        $message->refresh();

        return $message->status === MarketingCampaignMessage::QUEUED ? ($message->retry_at ?? CarbonImmutable::now()->addMinutes(MarketingSendingControls::RETRY_MINUTES)) : null;
    }

    /** The e-mail of $campaign for $enrolment's contact taken, in the language they prefer: Queued, or Skipped when it lacks a variable. */
    private function take(Workspace $workspace, MarketingCampaign $campaign, MarketingJourneyEnrolment $enrolment, string $address, string $sender, array $context): MarketingCampaignMessage
    {
        $template = $campaign->template;
        $contact  = $enrolment->contact;
        $version  = $this->checks->versionFor($this->checks->versions($template), $contact->preferred_language, $context['default'], $template->default_language);
        $missing  = $this->checks->missing($version, $this->renderer->values($contact, $sender));

        return $this->enrolments->takeEmail([
            'workspace_id'         => $workspace->id,
            'campaign_id'          => $campaign->id,
            'contact_id'           => $contact->id,
            'channel'              => MarketingCampaign::EMAIL,
            'address'              => $address,
            'journey_enrolment_id' => $enrolment->id,
            'language'             => $version->language,
            'template_version_id'  => $version->id,
            'status'               => $missing ? MarketingCampaignMessage::SKIPPED : MarketingCampaignMessage::QUEUED,
            'failure_reason'       => $missing ? $this->delivery->lacking($missing) : null,
            'attempts'             => 0,
        ]);
    }
}
