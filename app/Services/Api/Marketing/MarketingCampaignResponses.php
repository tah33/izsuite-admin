<?php

namespace App\Services\Api\Marketing;

use App\Jobs\FollowUpCampaignResponse;
use App\Models\User\Contact;
use App\Models\User\CrmActivity;
use App\Models\User\CrmLead;
use App\Models\User\CrmOption;
use App\Models\User\MarketingCampaign;
use App\Models\User\MarketingCampaignMessage;
use App\Models\User\Workspace;
use App\Repositories\User\CrmActivityRepository;
use App\Repositories\User\CrmLeadRepository;
use App\Repositories\User\CrmOptionRepository;
use App\Repositories\User\MarketingCampaignMessageRepository;
use App\Services\Crm\ActivityNotices;
use App\Services\Crm\LeadRouting;
use App\Services\Crm\LeadScoring;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\Notifications\Notice;
use App\Services\Shared\Notifications\Notifier;
use App\Services\User\Apps\WorkspaceApps;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * A campaign's responses followed up in CRM (Doc 21 section 21.32, Doc 17
 * section 17.27 - Phase D3a), as its follow-up says - see
 * MarketingCampaignFollowUps. A recipient's click on a link of its e-mail -
 * while clicks are tracked, CRM is on and their contact stands - makes, once
 * for each recipient and in the queue:
 *
 * - with leads: none while they have an open lead by that e-mail - it gains
 *   the campaign if it named none, its source kept (17.8), and the response
 *   goes in its history - else a lead from their contact: their name,
 *   company, job title, e-mail, phone, language and country, from Marketing
 *   Campaign - the business's lead source of that key, while it is on - the
 *   campaign its source details, at its lead location; given to the
 *   campaign's member while they may still own it there, else by the
 *   assignment rules, else waiting in the queue; scored, and its owner told;
 * - with activities: a Follow-up - the type of that key, else Task, else the
 *   first switched on - for the contact, due the next day at 10:00 in the
 *   business's time, with the usual reminder; given to the campaign's member
 *   while they may still view activities, else to the business's owner, who
 *   hears of it.
 *
 * Each is put down to the customer in the Activity Log.
 */
class MarketingCampaignResponses
{
    /** The hour, in the business's time, a follow-up is due the day after the response. */
    public const DUE_HOUR = 10;

    public function __construct(
        protected MarketingCampaignMessageRepository $messages,
        protected MarketingCampaignFollowUps $followUps,
        protected CrmLeadRepository $leads,
        protected CrmActivityRepository $activities,
        protected CrmOptionRepository $options,
        protected LeadRouting $routing,
        protected LeadScoring $scoring,
        protected ActivityNotices $notices,
        protected Notifier $notifier,
        protected BusinessCalendar $calendar,
    ) {}

    /** On each tracked click on $message's link to $url: its follow-up queued - none when its campaign makes none, or it was made. */
    public function responded(MarketingCampaignMessage $message, string $url): void
    {
        if ($message->crm_lead_id !== null || $message->crm_activity_id !== null || $message->contact_id === null || ! $message->campaign?->crm_follow_up) {
            return;
        }

        FollowUpCampaignResponse::dispatch($message->id, $url, now()->toIso8601String());
    }

    /** Message $messageId's response - a click on $url at $at - followed up, as the class says. */
    public function followUp(int $messageId, string $url, CarbonImmutable $at): void
    {
        $then = DB::transaction(function () use ($messageId, $url, $at) {
            $message  = $this->messages->lockedForFollowUp($messageId);
            $campaign = $message?->campaign;
            $contact  = $message?->contact;

            if (! $campaign?->crm_follow_up || $message->crm_lead_id !== null || $message->crm_activity_id !== null || ! $contact || $contact->isMerged()) {
                return null;
            }

            $workspace = $campaign->workspace;

            if (! WorkspaceApps::for($workspace)->has('crm')) {
                return null;
            }

            if ($campaign->crm_follow_up === MarketingCampaign::FOLLOW_UP_LEAD) {
                return $this->followUps->usesLeads($workspace) ? $this->lead($workspace, $campaign, $message, $contact, $url, $at) : null;
            }

            return $this->activity($workspace, $campaign, $message, $contact, $url, $at);
        });

        // What is left once it is saved: the Activity Log, a score, a notice.
        if ($then !== null) {
            $then();
        }
    }

    /** The lead $message's response goes to - an open one of theirs, or a new one - and what is left once it is saved. */
    private function lead(Workspace $workspace, MarketingCampaign $campaign, MarketingCampaignMessage $message, Contact $contact, string $url, CarbonImmutable $at): Closure
    {
        $open = $this->leads->openWithEmail($workspace, $message->address);

        if ($open) {
            if ($open->marketing_campaign_id === null) {
                $this->leads->update($open, ['marketing_campaign_id' => $campaign->id]);
            }

            $this->messages->update($message, ['crm_lead_id' => $open->id]);

            return fn () => ActivityLogService::recordCustomer($workspace, 'updated', "{$contact->name} responded to the campaign {$campaign->name}: clicked {$url}", $open);
        }

        $business = $contact->contact_type === Contact::TYPE_BUSINESS;
        $chosen   = $campaign->crm_follow_up_user_id;
        $ownerId  = $chosen !== null && $this->followUps->allows($workspace, $campaign, MarketingCampaign::FOLLOW_UP_LEAD, $chosen) ? $chosen : null;

        $lead = $this->leads->create($workspace, [
            'name'                  => $business ? ($contact->contact_person ?: $contact->name) : $contact->name,
            'business_name'         => $business ? $contact->name : null,
            'job_title'             => $contact->job_title,
            'email'                 => $message->address,
            'phone'                 => $contact->phone,
            'source_id'             => $this->option($workspace, 'lead_source', ['campaign'], false)?->id,
            'source_details'        => $campaign->name,
            'marketing_campaign_id' => $campaign->id,
            'location_id'           => $this->followUps->leadLocation($workspace, $campaign),
            'status'                => $ownerId === null ? CrmLead::NEW : CrmLead::ASSIGNED,
            'owner_id'              => $ownerId,
            'assigned_at'           => $ownerId === null ? null : now(),
            'first_assigned_at'     => $ownerId === null ? null : now(),
            'preferred_language'    => $contact->preferred_language,
            'address_country'       => $contact->billing_country,
            'notes'                 => "Clicked {$url} in the campaign e-mail {$campaign->name} on {$this->day($workspace, $at)}.",
            'custom_fields'         => [],
        ]);

        // As a lead added to the queue: the first assignment rule that fits gives it its owner.
        $routed = $ownerId === null ? $this->routing->route($workspace, $lead, []) : null;

        if ($routed) {
            $this->leads->update($lead, ['owner_id' => $routed['owner_id'], 'status' => CrmLead::ASSIGNED, 'assigned_at' => now(), 'first_assigned_at' => now()]);
        }

        $this->messages->update($message, ['crm_lead_id' => $lead->id]);

        return function () use ($workspace, $campaign, $lead) {
            $this->scoring->rescore($workspace, $lead->id);
            ActivityLogService::recordCustomer($workspace, 'created', "Added the lead {$lead->name} from the campaign {$campaign->name}", $lead);

            $lead = $this->leads->loadShown($lead);

            if ($lead->owner) {
                $this->notifier->send($workspace, [$lead->owner], new Notice(
                    trigger: 'leads.assigned',
                    key: "leads.assigned:{$lead->id}:{$lead->owner->id}:".$lead->assigned_at?->getTimestamp(),
                    title: "A lead from {$campaign->name}: {$lead->name}",
                    body: 'They clicked a link in its e-mail',
                    link: "/crm/leads/{$lead->id}",
                    subject: $lead,
                    email: true,
                ));
            }
        };
    }

    /** The follow-up activity $message's response plans for its contact, and what is left once it is saved - none when the business has no activity type. */
    private function activity(Workspace $workspace, MarketingCampaign $campaign, MarketingCampaignMessage $message, Contact $contact, string $url, CarbonImmutable $at): ?Closure
    {
        $type = $this->option($workspace, 'activity_type', ['follow_up', 'task'], true);

        if (! $type) {
            return null;
        }

        $chosen   = $campaign->crm_follow_up_user_id;
        $assignee = $chosen !== null && $this->followUps->allows($workspace, $campaign, MarketingCampaign::FOLLOW_UP_ACTIVITY, $chosen) ? $chosen : (int) $workspace->user_id;
        $due      = $at->setTimezone($this->calendar->timezone($workspace))->addDay()->setTime(self::DUE_HOUR, 0)->utc();

        $activity = $this->activities->create($workspace, [
            'type_id'        => $type->id,
            'subject'        => "Follow up: {$campaign->name}",
            'contact_id'     => $contact->id,
            'location_id'    => null,
            'assigned_to'    => $assignee,
            'due_at'         => $due,
            'remind_minutes' => CrmActivity::DEFAULT_REMINDER,
            'remind_at'      => $due->subMinutes(CrmActivity::DEFAULT_REMINDER),
            'description'    => "{$contact->name} clicked {$url} in the campaign e-mail {$campaign->name} on {$this->day($workspace, $at)}.",
            'status'         => CrmActivity::PLANNED,
        ]);

        $this->messages->update($message, ['crm_activity_id' => $activity->id]);

        return function () use ($workspace, $campaign, $contact, $activity) {
            ActivityLogService::recordCustomer($workspace, 'created', "Planned a follow-up of the campaign {$campaign->name} for {$contact->name}", $contact, ['activity_id' => $activity->id]);
            $this->notices->planned($workspace, $this->activities->withAssignee($activity), "A follow-up from {$campaign->name}: {$contact->name}");
        };
    }

    /**
     * The business's $kind of the first of $keys switched on - CRM's starter
     * lists started for a business with none - else, with $anyActive, the
     * first of its $kind switched on; or none.
     */
    private function option(Workspace $workspace, string $kind, array $keys, bool $anyActive): ?CrmOption
    {
        if (! $this->options->existsFor($workspace)) {
            $this->options->addStarter($workspace);
        }

        foreach ($keys as $key) {
            $option = $this->options->findByKey($workspace, $kind, $key);

            if ($option?->is_active) {
                return $option;
            }
        }

        return $anyActive ? $this->options->getFor($workspace)->where('kind', $kind)->where('is_active', true)->first() : null;
    }

    /** $at as the business reads the day: "17 Dec 2026". */
    private function day(Workspace $workspace, CarbonImmutable $at): string
    {
        return $at->setTimezone($this->calendar->timezone($workspace))->format('j M Y');
    }
}
