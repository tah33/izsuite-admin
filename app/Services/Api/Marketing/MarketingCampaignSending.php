<?php

namespace App\Services\Api\Marketing;

use App\Jobs\SendMarketingCampaign;
use App\Mail\MarketingCampaignMail;
use App\Models\User\MarketingCampaign;
use App\Models\User\MarketingCampaignMessage;
use App\Models\User\MarketingSuppression;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\AudienceRepository;
use App\Repositories\User\MarketingCampaignMessageRepository;
use App\Repositories\User\MarketingCampaignRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\WorkspaceAccess;
use App\Services\User\Apps\WorkspaceApps;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Doc 21 Phase C3a: a campaign going out (21.13, 21.15). Sent now, under
 * Send Campaigns - where Settings ask for approval, by someone who may
 * approve - or at its time, by the scheduler: its checks passing, each
 * recipient's message is taken, Queued - or Skipped, lacking a variable -
 * then sent through the queue, a batch at a time; each re-checked as it goes,
 * and Sent once the mail service takes it, else Failed. Paused, resumed and
 * cancelled while it goes out; tested on members of the business first.
 * Marketing turned off pauses it (21.37). Since Phase C4a, within the
 * sending controls (21.18): it waits out the quiet hours and the daily
 * limit, pauses once its plan's month is used up, leaves out the countries
 * campaigns are not sent to, holds back what the frequency cap does, tries a
 * refused e-mail again, and goes at izSuite's pace.
 */
class MarketingCampaignSending
{
    /** How many campaigns whose time has come one run of the scheduler starts. */
    public const DUE_PER_RUN = 25;

    /** How many members a test goes to. */
    public const MAX_TESTERS = 5;

    /** How long one run holds a campaign. */
    public const LOCK_SECONDS = 600;

    /** How long a campaign going out may go without a message sent before the scheduler sends it on again. */
    public const STALLED_MINUTES = 15;

    public function __construct(
        protected MarketingCampaignService $campaignService,
        protected MarketingCampaignRepository $campaigns,
        protected MarketingCampaignMessageRepository $messages,
        protected AudienceRepository $audiences,
        protected MarketingCampaignChecks $checks,
        protected MarketingEmailRenderer $renderer,
        protected MarketingUnsubscribeLinks $links,
        protected MarketingSettingService $marketing,
        protected WorkspaceAccess $access,
        protected BusinessCalendar $calendar,
        protected MarketingSendingControls $controls,
    ) {}

    /** Campaign $id's pre-send checks. */
    public function checks(Workspace $workspace, int $id): array
    {
        return $this->checks->run($workspace, $this->full($workspace, $id));
    }

    /** The business's members a test may go to. */
    public function testers(Workspace $workspace): Collection
    {
        return $this->campaigns->members($workspace);
    }

    /** A page of campaign $id's messages. */
    public function messages(Workspace $workspace, int $id, array $filters): LengthAwarePaginator
    {
        return $this->messages->page($this->campaignService->find($workspace, $id), $filters, (int) ($filters['page'] ?? 1));
    }

    /** Campaign $id sent now: a draft, or a scheduled one. */
    public function send(Workspace $workspace, User $user, int $id): MarketingCampaign
    {
        $campaign = $this->full($workspace, $id);

        if (! in_array($campaign->status, MarketingCampaign::SENDABLE, true)) {
            throw ValidationException::withMessages(['status' => $campaign->status === MarketingCampaign::AWAITING_APPROVAL
                ? 'It is awaiting approval: approve it, or send it back, first.'
                : 'It is '.MarketingCampaign::STATUS_NAMES[$campaign->status].': it is not sent now.']);
        }

        $approval = $this->approvalOn($workspace);

        if ($approval && ! $this->access->can('marketing.campaigns.approve')) {
            throw ValidationException::withMessages(['status' => 'Campaigns wait for approval here: schedule it, which asks for it, or have someone who may approve campaigns send it.']);
        }

        if ($problems = $this->checks->problems($workspace, $campaign)) {
            throw ValidationException::withMessages($problems);
        }

        $this->start($workspace, $campaign, $user, $approval);

        return $this->campaignService->find($workspace, $campaign->id);
    }

    /**
     * The scheduler's work: each scheduled campaign whose time has come
     * starts going out - or fails, with what stops it; with Marketing turned
     * off it is paused (21.37). How many started.
     */
    public function startDue(): int
    {
        // A campaign whose run died - its job failing, its worker stopped - goes on.
        foreach ($this->campaigns->stalled(self::STALLED_MINUTES) as $campaignId) {
            SendMarketingCampaign::dispatch($campaignId);
        }

        // Phase C4a: one whose wait is over - the quiet hours', the daily limit's, a retry's - goes on.
        foreach ($this->campaigns->wake(self::DUE_PER_RUN) as $campaignId) {
            SendMarketingCampaign::dispatch($campaignId);
        }

        $started = 0;

        foreach ($this->campaigns->due(self::DUE_PER_RUN) as $campaign) {
            $workspace = $campaign->workspace;

            if (! WorkspaceApps::for($workspace)->has('marketing')) {
                $this->halt($campaign, MarketingCampaign::PAUSED, 'Marketing was turned off when it was to go out.');

                continue;
            }

            if ($problems = $this->checks->problems($workspace, $campaign)) {
                $this->halt($campaign, MarketingCampaign::FAILED, 'It did not go out at its time: '.implode(' ', $problems));

                continue;
            }

            $this->start($workspace, $campaign, null);
            $started++;
        }

        return $started;
    }

    /**
     * Each recipient's message taken - Queued, or Skipped for a variable it
     * lacks - and the queue's job sent on its way. $by sent it now; none: at
     * its time. $approval: Settings ask for it, so their sending approves it.
     */
    public function start(Workspace $workspace, MarketingCampaign $campaign, ?User $by, bool $approval = false): void
    {
        $today    = $this->calendar->today($workspace)->toDateString();
        $template = $campaign->template;
        $versions = $this->checks->versions($template);
        $default  = $this->checks->defaultLanguage($workspace);
        $sender   = $this->renderer->senderOf($workspace, $template);
        $among    = $this->audiences->memberIds($workspace, $campaign->audience, $today);
        $rows     = [];

        // Phase C4a: none in a country campaigns are not sent to.
        foreach ($this->messages->recipientContacts($workspace, $among, $campaign->purpose->id, $today, countries: $this->controls->for($workspace)['countries'])->cursor() as $contact) {
            $version = $this->checks->versionFor($versions, $contact->preferred_language, $default, $template->default_language);
            $missing = $this->checks->missing($version, $this->renderer->values($contact, $sender['name']));

            $rows[] = [
                'workspace_id'        => $workspace->id,
                'campaign_id'         => $campaign->id,
                'contact_id'          => $contact->id,
                'channel'             => MarketingCampaign::EMAIL,
                'address'             => $contact->recipient_address,
                'language'            => $version->language,
                'template_version_id' => $version->id,
                'status'              => $missing ? MarketingCampaignMessage::SKIPPED : MarketingCampaignMessage::QUEUED,
                'failure_reason'      => $missing ? $this->lacking($missing) : null,
            ];
        }

        $began = DB::transaction(function () use ($campaign, $by, $approval, $rows) {
            $current = $this->campaigns->locked($campaign);

            // Sent now twice, or started by the scheduler meanwhile: once is enough.
            if (! $current || ! in_array($current->status, [...MarketingCampaign::SENDABLE, MarketingCampaign::PAUSED], true) || $current->started_at !== null) {
                return false;
            }

            $this->campaigns->update($campaign, [
                'status'         => MarketingCampaign::SENDING,
                'send_method'    => $by ? MarketingCampaign::NOW : ($campaign->send_method ?? MarketingCampaign::SCHEDULE),
                'scheduled_for'  => $by ? now() : $campaign->scheduled_for,
                'started_at'     => now(),
                'sent_by'        => $by?->id,
                'approved_by'    => $by && $approval ? $by->id : $campaign->approved_by,
                'approved_at'    => $by && $approval ? now() : $campaign->approved_at,
                'paused_by'      => null,
                'paused_at'      => null,
                'failure_reason' => null,
                'waiting_until'  => null,
                'waiting_for'    => null,
                'updated_by'     => $by?->id ?? $campaign->updated_by,
            ]);
            $this->messages->createMany($rows);

            $queued = collect($rows)->where('status', MarketingCampaignMessage::QUEUED)->count();
            $to     = $queued.' '.Str::plural('recipient', $queued);
            $what   = match (true) {
                $by === null                                    => "Campaign {$campaign->name} started going out at its time, to {$to}",
                $current->status === MarketingCampaign::PAUSED => "Resumed campaign {$campaign->name}, going out to {$to}",
                default                                        => "Sent campaign {$campaign->name} now, to {$to}",
            };
            ActivityLogService::record('updated', $what, $campaign, ['source' => $by ? 'api' : 'scheduler', 'skipped' => count($rows) - $queued], $by);

            return true;
        });

        if ($began) {
            SendMarketingCampaign::dispatch($campaign->id);
        }
    }

    /**
     * The queue job's work: the next batch of campaign $id's messages sent,
     * while it goes out - one run at a time - then the next batch's job, at
     * izSuite's pace; or, with none left, the campaign finished. Waiting, it
     * is the scheduler that sends it on (see startDue()).
     */
    public function deliver(int $campaignId): void
    {
        $lock = Cache::lock("marketing-campaign:{$campaignId}", self::LOCK_SECONDS);

        if (! $lock->get()) {
            SendMarketingCampaign::dispatch($campaignId)->delay(now()->addMinute());

            return;
        }

        try {
            $next = $this->deliverBatch($campaignId);
        } finally {
            $lock->release();
        }

        if ($next !== null) {
            SendMarketingCampaign::dispatch($campaignId)->delay($next > 0 ? now()->addSeconds($next) : null);
        }
    }

    /** Campaign $id paused while it goes out: what is being sent finishes, the rest waits. */
    public function pause(Workspace $workspace, User $user, int $id): MarketingCampaign
    {
        $campaign = $this->inStatus($workspace, $id, [MarketingCampaign::SENDING], 'it is not going out');

        DB::transaction(function () use ($campaign, $user) {
            $this->campaigns->update($campaign, ['status' => MarketingCampaign::PAUSED, 'paused_by' => $user->id, 'paused_at' => now(), 'waiting_until' => null, 'waiting_for' => null, 'updated_by' => $user->id]);

            ActivityLogService::record('updated', "Paused campaign {$campaign->name}", $campaign, ['source' => 'api']);
        });

        return $this->campaignService->find($workspace, $id);
    }

    /**
     * Campaign $id going out again - or, paused before it began, back on its
     * schedule while its time is ahead, else starting now, its checks passing.
     */
    public function resume(Workspace $workspace, User $user, int $id): MarketingCampaign
    {
        $campaign = $this->inStatus($workspace, $id, [MarketingCampaign::PAUSED], 'it is not paused');

        if ($campaign->started_at === null && $campaign->scheduled_for?->isFuture()) {
            DB::transaction(function () use ($campaign, $user) {
                $this->campaigns->update($campaign, ['status' => MarketingCampaign::SCHEDULED, 'paused_by' => null, 'paused_at' => null, 'failure_reason' => null, 'updated_by' => $user->id]);

                ActivityLogService::record('updated', "Resumed campaign {$campaign->name}: it goes out at its time", $campaign, ['source' => 'api']);
            });

            return $this->campaignService->find($workspace, $id);
        }

        if ($campaign->started_at === null) {
            $campaign = $this->full($workspace, $id);

            if ($problems = $this->checks->problems($workspace, $campaign)) {
                throw ValidationException::withMessages($problems);
            }

            $this->start($workspace, $campaign, $user);

            return $this->campaignService->find($workspace, $id);
        }

        // Phase C4a: its plan's month used up, it would only be paused again.
        $controls = $this->controls->for($workspace);

        if ($this->controls->room($workspace, $controls)['month'] === 0) {
            throw ValidationException::withMessages(['status' => $this->usedUp($controls)]);
        }

        DB::transaction(function () use ($campaign, $user) {
            $this->campaigns->update($campaign, ['status' => MarketingCampaign::SENDING, 'paused_by' => null, 'paused_at' => null, 'failure_reason' => null, 'updated_by' => $user->id]);

            ActivityLogService::record('updated', "Resumed campaign {$campaign->name}", $campaign, ['source' => 'api']);
        });

        SendMarketingCampaign::dispatch($campaign->id);

        return $this->campaignService->find($workspace, $id);
    }

    /** Campaign $id stopped while it goes out, or is paused - Cancelled: what is not yet sent never is. It is kept. */
    public function stop(Workspace $workspace, User $user, int $id): MarketingCampaign
    {
        $campaign = $this->inStatus($workspace, $id, MarketingCampaign::IN_PROGRESS, 'it is not going out');

        DB::transaction(function () use ($campaign, $user) {
            $this->campaigns->update($campaign, [
                'status'       => MarketingCampaign::CANCELLED,
                'cancelled_by' => $user->id,
                'cancelled_at' => now(),
                'finished_at'  => $campaign->started_at ? now() : null,
                'waiting_until' => null,
                'waiting_for'  => null,
                'updated_by'   => $user->id,
            ]);
            $unsent = $this->messages->cancelQueued($campaign);

            ActivityLogService::record('updated', "Stopped campaign {$campaign->name}".($unsent ? ": {$unsent} ".Str::plural('message', $unsent).' not sent' : ''), $campaign, ['source' => 'api']);
        });

        return $this->campaignService->find($workspace, $id);
    }

    /**
     * Campaign $id's e-mail - with made-up values, in $language if the
     * template has it - to the business's members $userIds, "[Test]" before
     * its subject, its unsubscribe link working for no one. Whom it went to.
     *
     * @return list<string>
     */
    public function test(Workspace $workspace, User $user, int $id, array $userIds, ?string $language): array
    {
        $campaign = $this->full($workspace, $id);
        $template = $campaign->template ?? throw ValidationException::withMessages(['template_id' => 'Choose its template first.']);
        $members  = $this->campaigns->members($workspace, $userIds);

        if ($members->count() !== count(array_unique($userIds))) {
            throw ValidationException::withMessages(['member_ids' => 'Choose members of your business.']);
        }

        $version = $this->checks->versionFor($this->checks->versions($template), $language, $this->checks->defaultLanguage($workspace), $template->default_language);
        $email   = $this->renderer->email($workspace, $template, $version->language, $version->subject, (string) $version->content, $version->fallbacks ?? [], null, $campaign->purpose?->name);

        try {
            foreach ($members as $member) {
                Mail::to($member->email)->send(new MarketingCampaignMail("[Test] {$email['subject']}", $email['html'], $email['sender_name'], $email['reply_to']));
            }
        } catch (Throwable $error) {
            report($error);

            throw ValidationException::withMessages(['member_ids' => 'The mail service did not take the test: try again in a while.']);
        }

        $names = $members->map(fn (User $member) => trim("{$member->first_name} {$member->last_name}"))->all();
        ActivityLogService::record('updated', "Sent a test of campaign {$campaign->name} to ".collect($names)->join(', ', ' and '), $campaign, ['source' => 'api', 'language' => $version->language]);

        return $names;
    }

    /**
     * One batch, within the sending controls: how many seconds the next one
     * waits - null when none comes now: the campaign done, stopped, paused,
     * or waiting for the scheduler to send it on.
     */
    private function deliverBatch(int $campaignId): ?int
    {
        $campaign = $this->campaigns->forSending($campaignId);

        if ($campaign?->status !== MarketingCampaign::SENDING) {
            return null;
        }

        $workspace = $campaign->workspace;

        if (! WorkspaceApps::for($workspace)->has('marketing')) {
            $this->halt($campaign, MarketingCampaign::PAUSED, 'Marketing was turned off while it was going out.');

            return null;
        }

        $controls = $this->controls->for($workspace);

        // Phase C4a (21.18): nothing goes in the quiet hours, nor past the day's e-mails or the plan's month.
        if ($end = $this->controls->quietEnd($controls, now())) {
            return $this->wait($campaign, $end, MarketingCampaign::QUIET_HOURS);
        }

        $room = $this->controls->room($workspace, $controls);

        if ($room['month'] === 0) {
            $this->halt($campaign, MarketingCampaign::PAUSED, $this->usedUp($controls));

            return null;
        }

        if ($room['day'] === 0) {
            return $this->wait($campaign, $this->controls->tomorrow($controls), MarketingCampaign::DAILY_LIMIT);
        }

        $batch = $this->messages->queued($campaign, min(MarketingCampaignMessage::BATCH, $room['day'] ?? PHP_INT_MAX, $room['month'] ?? PHP_INT_MAX));

        if ($batch->isEmpty()) {
            // Those still Queued wait for their next try.
            if ($next = $this->messages->nextRetry($campaign)) {
                return $this->wait($campaign, $next, MarketingCampaign::RETRY);
            }

            $this->finish($campaign);

            return null;
        }

        $today  = $this->calendar->today($workspace)->toDateString();
        $sender = $campaign->template ? $this->renderer->senderOf($workspace, $campaign->template)['name'] : '';
        $sent   = 0;

        foreach ($batch as $message) {
            // Paused or cancelled meanwhile: the rest waits, or never goes.
            if ($this->campaigns->statusOf($campaign) !== MarketingCampaign::SENDING) {
                return null;
            }

            $sent += (int) $this->deliverOne($workspace, $campaign, $message, $today, $sender, $controls);
        }

        if ($this->messages->hasQueued($campaign)) {
            return $this->campaigns->statusOf($campaign) === MarketingCampaign::SENDING ? $this->controls->pace($sent) : null;
        }

        $this->finish($campaign);

        return null;
    }

    /** Phase C4a: $campaign, going out, waits until $until for $for - the scheduler sends it on then (see MarketingCampaignRepository::wake()). */
    private function wait(MarketingCampaign $campaign, CarbonInterface $until, string $for): ?int
    {
        $this->campaigns->update($campaign, ['waiting_until' => CarbonImmutable::instance($until)->utc(), 'waiting_for' => $for]);

        return null;
    }

    /** Why a campaign is paused once its plan's month is used up. */
    private function usedUp(array $controls): string
    {
        return 'The '.number_format((int) $controls['allowance']).' campaign e-mails a month on the business\'s plan are used up for this month: resume it next month, or once on a plan with more.';
    }

    /**
     * $message sent - true - or skipped, its recipient no longer to be sent
     * it; or the mail service refusing it, left Queued for its next try, or,
     * its tries used up, failed.
     */
    private function deliverOne(Workspace $workspace, MarketingCampaign $campaign, MarketingCampaignMessage $message, string $today, string $sender, array $controls): bool
    {
        $contact = $message->contact;
        $version = $message->version;
        $skip    = match (true) {
            $contact === null || ! $contact->is_active || $contact->merged_into_id !== null => 'Its contact was deleted, merged or deactivated.',
            MarketingSuppression::normalize('email', $contact->email) !== $message->address => 'Its contact\'s e-mail address changed.',
            ! $this->messages->stillAgreed($workspace, $contact->id, $campaign->consent_purpose_id, $today) => 'No longer to be sent marketing by e-mail: unsubscribed, on the suppression list, or its consent withdrawn.',
            $version === null || $campaign->template === null => 'Its template version was deleted.',
            // Phase C4a (21.18): a country campaigns are not sent to, and the frequency cap.
            in_array($contact->billing_country, $controls['countries'], true) => 'Its contact is now in '.$this->controls->countryNames([$contact->billing_country]).', where campaigns are not sent.',
            $this->controls->capped($workspace, $controls, $message->address) => 'Its address already had '.$this->controls->capText($controls).', the frequency cap.',
            default => null,
        };

        if ($skip !== null) {
            $this->messages->update($message, ['status' => MarketingCampaignMessage::SKIPPED, 'retry_at' => null, 'failure_reason' => $skip]);

            return false;
        }

        $link   = $this->links->make($workspace, $message->address, $contact->id, $sender, 'campaign', $message->id);
        // Phase D1 (21.16): its own tracking token, which its open image and its links name - as Settings allow.
        $token    = Str::random(40);
        $tracking = ['token' => $token, 'opens' => $controls['track_opens'], 'clicks' => $controls['track_clicks']];
        $email    = $this->renderer->email($workspace, $campaign->template, $version->language, $version->subject, (string) $version->content, $version->fallbacks ?? [], $contact, $campaign->purpose?->name, $link, $tracking);

        if ($email['missing'] !== []) {
            $this->messages->update($message, ['status' => MarketingCampaignMessage::SKIPPED, 'subject' => Str::limit($email['subject'], 250), 'retry_at' => null, 'failure_reason' => $this->lacking($email['missing'])]);

            return false;
        }

        $attempts = $message->attempts + 1;

        try {
            $sent = Mail::to($message->address)->send(new MarketingCampaignMail($email['subject'], $email['html'], $email['sender_name'], $email['reply_to'], $link));

            $this->messages->update($message, [
                'status'             => MarketingCampaignMessage::SENT,
                'subject'            => Str::limit($email['subject'], 250),
                'sent_at'            => now(),
                'provider_reference' => $sent?->getMessageId(),
                'attempts'           => $attempts,
                'retry_at'           => null,
                'failure_reason'     => null,
                'token_hash'         => $tracking['opens'] || $tracking['clicks'] ? hash('sha256', $token) : null,
                'links'              => $email['links'] !== [] ? $email['links'] : null,
            ]);

            return true;
        } catch (Throwable $error) {
            report($error);

            // Phase C4a: tried again, 15 minutes on, while the business's tries last (21.18: not indefinitely).
            $retryAt = $this->controls->retryAt($controls, $attempts);

            $this->messages->update($message, [
                'status'         => $retryAt ? MarketingCampaignMessage::QUEUED : MarketingCampaignMessage::FAILED,
                'subject'        => Str::limit($email['subject'], 250),
                'attempts'       => $attempts,
                'retry_at'       => $retryAt,
                'failure_reason' => Str::limit('The mail service refused it: '.$error->getMessage(), MarketingCampaignMessage::MAX_REASON - 3),
            ]);

            return false;
        }
    }

    /** Every message dealt with: Sent - or Failed, when none went. */
    private function finish(MarketingCampaign $campaign): void
    {
        $counts = $this->messages->counts($campaign);
        $none   = $counts[MarketingCampaignMessage::SENT] === 0;
        $tally  = "{$counts['sent']} sent, {$counts['failed']} failed, {$counts['skipped']} skipped";

        DB::transaction(function () use ($campaign, $none, $tally) {
            $this->campaigns->update($campaign, [
                'status'         => $none ? MarketingCampaign::FAILED : MarketingCampaign::SENT,
                'finished_at'    => now(),
                'failure_reason' => $none ? "None went: {$tally}." : null,
                'waiting_until'  => null,
                'waiting_for'    => null,
            ]);

            ActivityLogService::record('updated', $none ? "Campaign {$campaign->name} failed: none went - {$tally}" : "Campaign {$campaign->name} has gone out: {$tally}", $campaign, ['source' => 'queue']);
        });
    }

    /** $campaign stopped by the system - paused or failed - with why. */
    private function halt(MarketingCampaign $campaign, string $status, string $why, string $source = 'scheduler'): void
    {
        DB::transaction(function () use ($campaign, $status, $why, $source) {
            $paused = $status === MarketingCampaign::PAUSED;

            $this->campaigns->update($campaign, [
                'status'         => $status,
                'paused_by'      => null,
                'paused_at'      => $paused ? now() : $campaign->paused_at,
                'failure_reason' => Str::limit($why, MarketingCampaign::MAX_REASON - 3),
                'waiting_until'  => null,
                'waiting_for'    => null,
            ]);

            ActivityLogService::record('updated', ($paused ? "Paused campaign {$campaign->name}" : "Campaign {$campaign->name} failed").": {$why}", $campaign, ['source' => $source]);
        });
    }

    /** Marketing turned off (21.37): the business's scheduled campaigns, and those going out, paused. How many. */
    public function pauseAll(Workspace $workspace): int
    {
        $campaigns = $this->campaigns->pausable($workspace);

        foreach ($campaigns as $campaign) {
            $this->halt($campaign, MarketingCampaign::PAUSED, 'Marketing was turned off.', 'api');
        }

        return $campaigns->count();
    }

    /** Campaign $id - 404 unless the business's - with what it uses in full: its audience's rules, its template's languages. */
    private function full(Workspace $workspace, int $id): MarketingCampaign
    {
        return $this->campaigns->forSending($this->campaignService->find($workspace, $id)->id);
    }

    /** Campaign $id, refused unless its status is one of $statuses. */
    private function inStatus(Workspace $workspace, int $id, array $statuses, string $not): MarketingCampaign
    {
        $campaign = $this->campaignService->find($workspace, $id);

        if (! in_array($campaign->status, $statuses, true)) {
            throw ValidationException::withMessages(['status' => 'It is '.MarketingCampaign::STATUS_NAMES[$campaign->status].": {$not}."]);
        }

        return $campaign;
    }

    /** Why a recipient lacking $variables is skipped. */
    private function lacking(array $variables): string
    {
        $names = collect($variables)->map(fn (string $variable) => MarketingEmailRenderer::VARIABLES[$variable] ?? $variable)->join(', ', ' and ');

        return "No {$names}, which its e-mail uses without a fallback.";
    }

    private function approvalOn(Workspace $workspace): bool
    {
        return (bool) $this->marketing->show($workspace)['settings']->campaign_approval;
    }
}
