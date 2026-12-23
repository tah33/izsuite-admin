<?php

namespace App\Services\Api\Marketing;

use App\Models\User\MarketingCampaign;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\MarketingCampaignMessageRepository;
use App\Repositories\User\MarketingCampaignRepository;
use App\Repositories\User\MarketingEngagementRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\Features;
use App\Services\User\Apps\WorkspaceApps;
use App\Support\FeatureCatalog;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Doc 21 Phase E3c: recurring campaigns (21.10). At each of its times a
 * recurring campaign, scheduled, makes a campaign of its own - "Spring Sale
 * #2" - with what it sends, to its audience as it then stands, approved as it
 * was; that one goes out as a scheduled campaign does (see
 * MarketingCampaignSending::startDue()), with its own messages, engagement
 * and results. Then on to its next time - those the scheduler missed are not
 * made, the one made going for them - or, its end come, it is Completed.
 * Paused, it makes none until it is resumed; Marketing turned off pauses it,
 * as it does a scheduled campaign.
 */
class MarketingRecurringCampaigns
{
    /** How many recurring campaigns one run of the scheduler makes campaigns for. */
    public const DUE_PER_RUN = 25;

    public function __construct(
        protected MarketingCampaignService $campaignService,
        protected MarketingCampaignRepository $campaigns,
        protected MarketingCampaignMessageRepository $messages,
        protected MarketingEngagementRepository $engagements,
        protected MarketingCampaignRecurrence $recurrence,
        protected BusinessCalendar $calendar,
    ) {}

    /** The scheduler's work: each recurring campaign whose time has come makes its campaign. How many were made. */
    public function makeDue(): int
    {
        $made = 0;

        foreach ($this->campaigns->recurringDue(self::DUE_PER_RUN) as $recurring) {
            if (! WorkspaceApps::for($recurring->workspace)->has('marketing')) {
                $this->halt($recurring, 'Marketing was turned off when it was to go out.');

                continue;
            }

            if (! Features::enabled(FeatureCatalog::CAMPAIGNS, $recurring->workspace)) {
                $this->halt($recurring, MarketingCampaign::HELD_BACK);

                continue;
            }

            $made += (int) $this->make($recurring->workspace, $recurring);
        }

        return $made;
    }

    /** Recurring campaign $campaign, scheduled, paused: none of its campaigns are made until it is resumed. */
    public function pause(User $user, MarketingCampaign $campaign): void
    {
        if ($campaign->status !== MarketingCampaign::SCHEDULED) {
            throw ValidationException::withMessages(['status' => 'It is '.MarketingCampaign::STATUS_NAMES[$campaign->status].': it is not scheduled.']);
        }

        DB::transaction(function () use ($user, $campaign) {
            $this->campaigns->update($campaign, ['status' => MarketingCampaign::PAUSED, 'paused_by' => $user->id, 'paused_at' => now(), 'updated_by' => $user->id]);

            ActivityLogService::record('updated', "Paused recurring campaign {$campaign->name}: none of its campaigns go out until it is resumed", $campaign, ['source' => 'api']);
        });
    }

    /**
     * Recurring campaign $campaign, paused, resumed: on to its next time -
     * those passed while it was paused are not made - or, its end passed
     * meanwhile, Completed.
     */
    public function resume(Workspace $workspace, User $user, MarketingCampaign $campaign): void
    {
        if ($campaign->status !== MarketingCampaign::PAUSED) {
            throw ValidationException::withMessages(['status' => 'It is '.MarketingCampaign::STATUS_NAMES[$campaign->status].': it is not paused.']);
        }

        $zone = $this->calendar->timezone($workspace);
        $next = $campaign->scheduled_for?->isFuture()
            ? CarbonImmutable::instance($campaign->scheduled_for)
            : $this->recurrence->after($campaign, now(), $zone, (int) $campaign->repeat_made);

        DB::transaction(function () use ($user, $campaign, $next, $zone) {
            $this->campaigns->update($campaign, [
                ...($next ? ['status' => MarketingCampaign::SCHEDULED, 'scheduled_for' => $next] : ['status' => MarketingCampaign::COMPLETED, 'finished_at' => now()]),
                'paused_by'      => null,
                'paused_at'      => null,
                'failure_reason' => null,
                'updated_by'     => $user->id,
            ]);

            ActivityLogService::record('updated', $next
                ? "Resumed recurring campaign {$campaign->name}: the next goes out on {$this->local($next, $zone)}"
                : "Resumed recurring campaign {$campaign->name}: its times had all passed, so it is completed", $campaign, ['source' => 'api']);
        });
    }

    /**
     * A page of the campaigns campaign $id made as a recurring one, the latest
     * first - each with how many e-mails it sent, and how many of those were
     * opened and clicked.
     */
    public function occurrences(Workspace $workspace, int $id, int $page): LengthAwarePaginator
    {
        $made    = $this->campaigns->occurrences($this->campaignService->find($workspace, $id), $page);
        $ids     = $made->getCollection()->pluck('id')->all();
        $sent    = $this->messages->sentCounts($ids);
        $engaged = $this->engagements->uniqueCounts($ids);

        $made->getCollection()->each(fn (MarketingCampaign $campaign) => $campaign->setRelation('figures', [
            'sent'    => $sent[$campaign->id] ?? 0,
            'opened'  => $engaged[$campaign->id]['open'] ?? 0,
            'clicked' => $engaged[$campaign->id]['click'] ?? 0,
        ]));

        return $made;
    }

    /**
     * $recurring's campaign for its time made - scheduled then, so the same
     * run of the scheduler starts it - and $recurring on to its first time
     * after now, or Completed. Whether one was made: none when it was made
     * meanwhile, paused or cancelled.
     */
    private function make(Workspace $workspace, MarketingCampaign $recurring): bool
    {
        $zone = $this->calendar->timezone($workspace);

        return DB::transaction(function () use ($recurring, $zone) {
            $current = $this->campaigns->locked($recurring);

            if (! $current || $current->status !== MarketingCampaign::SCHEDULED || ! $current->isRecurring() || $current->scheduled_for->isFuture()) {
                return false;
            }

            $number = (int) $current->repeat_made + 1;
            $made   = $this->campaigns->create([
                'workspace_id'          => $current->workspace_id,
                'recurring_id'          => $current->id,
                'occurrence'            => $number,
                'name'                  => $this->name($current->name, $number),
                'channel'               => $current->channel,
                'location_id'           => $current->location_id,
                'audience_id'           => $current->audience_id,
                'consent_purpose_id'    => $current->consent_purpose_id,
                'template_id'           => $current->template_id,
                'objective'             => $current->objective,
                'tags'                  => $current->tags,
                'crm_follow_up'         => $current->crm_follow_up,
                'crm_follow_up_user_id' => $current->crm_follow_up_user_id,
                'send_method'           => MarketingCampaign::RECURRING,
                'scheduled_for'         => $current->scheduled_for,
                'status'                => MarketingCampaign::SCHEDULED,
                'scheduled_by'          => $current->scheduled_by,
                'approved_by'           => $current->approved_by,
                'approved_at'           => $current->approved_at,
            ]);

            $next = $this->recurrence->after($current, now(), $zone, $number);

            $this->campaigns->update($current, [
                'repeat_made' => $number,
                ...($next ? ['scheduled_for' => $next] : ['status' => MarketingCampaign::COMPLETED, 'finished_at' => now()]),
            ]);

            ActivityLogService::record('created', "Added campaign {$made->name}, made by recurring campaign {$current->name}", $made, ['source' => 'scheduler']);
            ActivityLogService::record('updated', $next
                ? "Recurring campaign {$current->name} made {$made->name}, going out now; the next goes out on {$this->local($next, $zone)}"
                : "Recurring campaign {$current->name} made {$made->name}, its last: it is completed", $current, ['source' => 'scheduler']);

            return true;
        });
    }

    /** $recurring paused by the system, with why. */
    private function halt(MarketingCampaign $recurring, string $why): void
    {
        DB::transaction(function () use ($recurring, $why) {
            $this->campaigns->update($recurring, ['status' => MarketingCampaign::PAUSED, 'paused_by' => null, 'paused_at' => now(), 'failure_reason' => $why]);

            ActivityLogService::record('updated', "Paused campaign {$recurring->name}: {$why}", $recurring, ['source' => 'scheduler']);
        });
    }

    /** The name of the campaign $number of recurring campaign $name: "Spring Sale #2", its name cut short to fit. */
    private function name(string $name, int $number): string
    {
        $suffix = " #{$number}";

        return rtrim(mb_substr($name, 0, MarketingCampaign::MAX_NAME - mb_strlen($suffix))).$suffix;
    }

    /** $moment as the business reads it: "20 Dec 2026, 10:00". */
    private function local(DateTimeInterface $moment, string $zone): string
    {
        return CarbonImmutable::instance($moment)->setTimezone($zone)->format('j M Y, H:i');
    }
}
