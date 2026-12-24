<?php

namespace App\Services\Api\Marketing;

use App\Models\User\MarketingCampaign;
use App\Models\User\MarketingTemplate;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\AudienceRepository;
use App\Repositories\User\LocationRepository;
use App\Repositories\User\MarketingCampaignMessageRepository;
use App\Repositories\User\MarketingCampaignRepository;
use App\Repositories\User\MarketingTemplateRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\LocationAccess;
use App\Services\Shared\WorkspaceAccess;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Campaigns (Doc 21 sections 21.10 to 21.12, Phase C2a): a draft written -
 * its scope, audience, consent purpose and template, and its objective, tags
 * and notes - then scheduled for a time in the business's time zone. Where
 * Settings ask for approval, a member who may not approve campaigns asks for
 * it: someone who may approves it, scheduled so, or sends it back to a draft
 * with the reason. Taken back to a draft to change what it sends; cancelled,
 * it is kept; deleted only while it never sent. Sending - Send Now, the
 * pre-send checks and the scheduled time - comes with Phase C3. Since Phase
 * E3c, scheduled with a repeat it is recurring: its first time, how often and
 * till when; once it has made campaigns, it stays recurring and is kept.
 */
class MarketingCampaignService
{
    public function __construct(
        protected MarketingCampaignRepository $campaigns,
        protected MarketingCampaignMessageRepository $messages,
        protected AudienceRepository $audiences,
        protected MarketingTemplateRepository $templates,
        protected LocationRepository $locations,
        protected MarketingConsentPurposeService $purposes,
        protected MarketingSettingService $marketing,
        protected MarketingEmailRenderer $renderer,
        protected WorkspaceAccess $access,
        protected LocationAccess $locationAccess,
        protected BusinessCalendar $calendar,
    ) {}

    /** A page of the campaigns at the locations the user may use, as the list shows them - each recurring one's campaigns too; $filters are validated (see ListMarketingCampaignsRequest). */
    public function list(Workspace $workspace, array $filters): LengthAwarePaginator
    {
        return $this->campaigns->list($workspace, [...$filters, 'location_ids' => $this->access->locations()], (int) ($filters['page'] ?? 1));
    }

    /**
     * What a campaign is made from: the business's audiences, its templates
     * not inactive, its consent purposes switched on and the user's locations;
     * where a new one starts - the whole business for a member who may use
     * every location, else their own - and whether scheduling waits for
     * approval when they do it.
     *
     * @return array{audiences: Collection, templates: Collection, purposes: Collection, locations: Collection, location_id: ?int, whole_business: bool, approval: bool}
     */
    public function options(Workspace $workspace): array
    {
        $every = $this->access->locations() === null;

        return [
            'audiences'      => $this->audiences->choices($workspace),
            'templates'      => $this->templates->choices($workspace),
            'purposes'       => $this->activePurposes($workspace),
            'locations'      => $this->locations->activeFor($workspace)->filter(fn ($location) => $this->access->usesLocation($location->id))->values(),
            'location_id'    => $every ? null : $this->locationAccess->defaultFor($workspace),
            'whole_business' => $every,
            'approval'       => $this->waitsForApproval($workspace),
        ];
    }

    /** Campaign $id, with what it uses, who acted on it and whom it comes from - its template's sender. */
    public function find(Workspace $workspace, int $id): MarketingCampaign
    {
        $campaign = $this->campaigns->findFor($workspace, $id) ?? abort(404, 'Campaign not found.');

        // Phase C3a: once it began going out, how many of its messages have each status.
        $campaign->setRelation('messageCounts', $campaign->started_at ? $this->messages->counts($campaign) : null);

        return $campaign->setRelation('sender', $campaign->template
            ? $this->renderer->senderOf($workspace, $campaign->template)
            : $this->marketing->senderOf($workspace));
    }

    /** A new campaign, a draft; $data is validated (see SaveMarketingCampaignRequest). */
    public function create(Workspace $workspace, User $user, array $data): MarketingCampaign
    {
        if (! array_key_exists('location_id', $data)) {
            $data['location_id'] = $this->access->locations() === null ? null : $this->locationAccess->defaultFor($workspace);
        }

        $fields = $this->fields($workspace, $data, null);

        return DB::transaction(function () use ($workspace, $user, $fields) {
            $campaign = $this->campaigns->create([
                ...$fields,
                'workspace_id' => $workspace->id,
                'channel'      => MarketingCampaign::EMAIL,
                'status'       => MarketingCampaign::DRAFT,
                'created_by'   => $user->id,
                'updated_by'   => $user->id,
            ]);

            ActivityLogService::record('created', "Added campaign {$campaign->name}", $campaign, ['source' => 'api']);

            return $this->find($workspace, $campaign->id);
        });
    }

    /** Campaign $id changed: a draft's every field, another's name, objective, tags and notes only. */
    public function update(Workspace $workspace, User $user, int $id, array $data): MarketingCampaign
    {
        $campaign = $this->find($workspace, $id);
        $fields   = $this->fields($workspace, $data, $campaign);
        $changed  = array_keys(array_filter($fields, fn ($value, string $key) => $campaign->{$key} !== $value, ARRAY_FILTER_USE_BOTH));

        // Nothing changed: nothing saved, nor logged.
        if ($changed === []) {
            ActivityLogService::skipForThisRequest();

            return $campaign;
        }

        $before = $campaign->name;

        return DB::transaction(function () use ($workspace, $user, $campaign, $fields, $changed, $before) {
            $this->campaigns->update($campaign, [...$fields, 'updated_by' => $user->id]);

            $what = $changed === ['name'] ? "Renamed campaign {$before} to {$campaign->name}" : "Updated campaign {$campaign->name}";
            ActivityLogService::record('updated', $what, $campaign, ['source' => 'api', 'fields' => $changed]);

            return $this->find($workspace, $campaign->id);
        });
    }

    /**
     * Campaign $id given its time - $data's day and time, in the business's
     * time zone, at least LEAD_MINUTES ahead - once it has what it needs:
     * scheduled, or awaiting approval when Settings ask for it and the user
     * may not approve campaigns. A scheduled one is rescheduled so. Phase
     * E3c: with $data's repeat it is recurring, that time its first.
     */
    public function schedule(Workspace $workspace, User $user, int $id, array $data): MarketingCampaign
    {
        $campaign = $this->find($workspace, $id);

        if (! $campaign->isDraft() && ! $campaign->isWaiting()) {
            throw ValidationException::withMessages(['status' => 'It is '.MarketingCampaign::STATUS_NAMES[$campaign->status].': it is no longer scheduled.']);
        }

        $when   = CarbonImmutable::createFromFormat('Y-m-d H:i', "{$data['send_on']} {$data['send_time']}", $this->calendar->timezone($workspace))->utc();
        $repeat = $this->repeat($campaign, $data, $when);
        $this->ready($workspace, $campaign, $when, false);

        $on    = $this->approvalOn($workspace);
        $waits = $on && ! $this->access->can('marketing.campaigns.approve');
        $was   = $campaign->status;

        return DB::transaction(function () use ($workspace, $user, $campaign, $when, $repeat, $on, $waits, $was) {
            $this->campaigns->update($campaign, [
                ...$repeat,
                'status'        => $waits ? MarketingCampaign::AWAITING_APPROVAL : MarketingCampaign::SCHEDULED,
                'send_method'   => $repeat['repeat_unit'] ? MarketingCampaign::RECURRING : MarketingCampaign::SCHEDULE,
                'scheduled_for' => $when,
                'scheduled_by'  => $user->id,
                'requested_by'  => $waits ? $user->id : null,
                'requested_at'  => $waits ? now() : null,
                // Approval asked for: an approver's own scheduling is their approval.
                'approved_by'   => $on && ! $waits ? $user->id : null,
                'approved_at'   => $on && ! $waits ? now() : null,
                'returned_by'   => null,
                'returned_at'   => null,
                'return_reason' => null,
                'updated_by'    => $user->id,
            ]);

            // Phase E3c: a recurring one's, "every week from 20 Dec 2026, 10:00, until 31 Jan 2027".
            $at   = $campaign->isRecurring() ? $this->recurs($workspace, $campaign) : $this->local($workspace, $when);
            $what = match (true) {
                $waits && $campaign->isRecurring()       => "Asked for approval of campaign {$campaign->name}, to go out {$at}",
                $waits                                   => "Asked for approval of campaign {$campaign->name}, to go out on {$at}",
                $campaign->isRecurring()                 => ($was === MarketingCampaign::SCHEDULED ? 'Rescheduled' : 'Scheduled')." campaign {$campaign->name} to go out {$at}",
                $was === MarketingCampaign::SCHEDULED    => "Rescheduled campaign {$campaign->name} for {$at}",
                default                                  => "Scheduled campaign {$campaign->name} for {$at}",
            };
            ActivityLogService::record('updated', $what, $campaign, ['source' => 'api', 'status_before' => $was]);

            return $this->find($workspace, $campaign->id);
        });
    }

    /** Campaign $id, awaiting approval, approved: scheduled for the time asked - while it is still to come, and it still has what it needs. */
    public function approve(Workspace $workspace, User $user, int $id): MarketingCampaign
    {
        $campaign = $this->awaiting($workspace, $id);
        $this->ready($workspace, $campaign, CarbonImmutable::instance($campaign->scheduled_for), true);

        return DB::transaction(function () use ($workspace, $user, $campaign) {
            $this->campaigns->update($campaign, [
                'status'      => MarketingCampaign::SCHEDULED,
                'approved_by' => $user->id,
                'approved_at' => now(),
                'updated_by'  => $user->id,
            ]);

            ActivityLogService::record('updated', "Approved campaign {$campaign->name}, to go out on {$this->local($workspace, $campaign->scheduled_for)}", $campaign, ['source' => 'api']);

            return $this->find($workspace, $campaign->id);
        });
    }

    /** Campaign $id, awaiting approval, sent back to a draft with $reason, its time cleared. */
    public function sendBack(Workspace $workspace, User $user, int $id, string $reason): MarketingCampaign
    {
        $campaign = $this->awaiting($workspace, $id);
        $reason   = trim($reason);

        return DB::transaction(function () use ($workspace, $user, $campaign, $reason) {
            $this->campaigns->update($campaign, [
                ...$this->unscheduled(),
                'returned_by'   => $user->id,
                'returned_at'   => now(),
                'return_reason' => $reason,
                'updated_by'    => $user->id,
            ]);

            ActivityLogService::record('updated', "Sent back campaign {$campaign->name}: {$reason}", $campaign, ['source' => 'api']);

            return $this->find($workspace, $campaign->id);
        });
    }

    /** Campaign $id, awaiting approval or scheduled, taken back to a draft: its time and approval cleared. */
    public function unschedule(Workspace $workspace, User $user, int $id): MarketingCampaign
    {
        $campaign = $this->find($workspace, $id);
        $was      = $campaign->status;

        // Phase C3a: one that failed at its time, before it began, comes back to a draft too, to be put right.
        if (! $campaign->isWaiting() && ! $campaign->failedBeforeStart()) {
            throw ValidationException::withMessages(['status' => 'It is '.MarketingCampaign::STATUS_NAMES[$was].': it is not waiting to go out.']);
        }

        return DB::transaction(function () use ($workspace, $user, $campaign, $was) {
            $this->campaigns->update($campaign, [...$this->unscheduled(), 'updated_by' => $user->id]);

            $what = match ($was) {
                MarketingCampaign::AWAITING_APPROVAL => "Withdrew campaign {$campaign->name} from approval",
                MarketingCampaign::FAILED            => "Took campaign {$campaign->name} back to a draft",
                default                              => "Unscheduled campaign {$campaign->name}",
            };
            ActivityLogService::record('updated', $what, $campaign, ['source' => 'api', 'status_before' => $was]);

            return $this->find($workspace, $campaign->id);
        });
    }

    /** Campaign $id, awaiting approval or scheduled, cancelled: kept, never sent. */
    public function cancel(Workspace $workspace, User $user, int $id): MarketingCampaign
    {
        $campaign = $this->waiting($workspace, $id);
        $was      = $campaign->status;

        return DB::transaction(function () use ($workspace, $user, $campaign, $was) {
            $this->campaigns->update($campaign, [
                'status'       => MarketingCampaign::CANCELLED,
                'cancelled_by' => $user->id,
                'cancelled_at' => now(),
                'updated_by'   => $user->id,
            ]);

            $what = $campaign->isRecurring() ? "Cancelled recurring campaign {$campaign->name}: no more of its campaigns go out" : "Cancelled campaign {$campaign->name}";
            ActivityLogService::record('updated', $what, $campaign, ['source' => 'api', 'status_before' => $was]);

            return $this->find($workspace, $campaign->id);
        });
    }

    /** Campaign $id deleted: a draft, or a cancelled one - one that never sent. */
    public function delete(Workspace $workspace, int $id): void
    {
        $campaign = $this->find($workspace, $id);

        if (! in_array($campaign->status, MarketingCampaign::DELETABLE, true)) {
            throw ValidationException::withMessages(['status' => $campaign->isWaiting()
                ? 'It is '.MarketingCampaign::STATUS_NAMES[$campaign->status].': take it back to a draft, or cancel it, first.'
                : 'It is '.MarketingCampaign::STATUS_NAMES[$campaign->status].': it is kept, with its history.']);
        }

        // Phase E3c: a recurring one that made campaigns is kept, with them.
        if ($made = (int) $campaign->repeat_made) {
            throw ValidationException::withMessages(['status' => 'It made '.($made === 1 ? '1 campaign' : "{$made} campaigns").': it is kept, with them.']);
        }

        // Phase C3a: one that sent e-mails - stopped while it went out - is kept, with them.
        if ($sent = $this->messages->sentCount($campaign)) {
            throw ValidationException::withMessages(['status' => 'It sent '.($sent === 1 ? '1 e-mail' : "{$sent} e-mails").': it is kept, with its history.']);
        }

        DB::transaction(function () use ($campaign) {
            $this->campaigns->delete($campaign);

            ActivityLogService::record('deleted', "Deleted campaign {$campaign->name}", $campaign, ['source' => 'api']);
        });
    }

    /**
     * $data's fields for $campaign - none for a new one. What it uses is the
     * business's own, and a choice kept as it was passes even once switched
     * off; on one no longer a draft only its name, objective, tags and notes
     * change.
     */
    private function fields(Workspace $workspace, array $data, ?MarketingCampaign $campaign): array
    {
        $fields = [];

        if (array_key_exists('name', $data)) {
            $fields['name'] = trim($data['name']);
        }

        if (array_key_exists('objective', $data)) {
            $fields['objective'] = $data['objective'] ?: null;
        }

        if (array_key_exists('tags', $data)) {
            $fields['tags'] = $this->tags($data['tags'] ?? []);
        }

        if (array_key_exists('notes', $data)) {
            $fields['notes'] = filled($data['notes']) ? trim($data['notes']) : null;
        }

        foreach (MarketingCampaign::SENDING_FIELDS as $key) {
            if (! array_key_exists($key, $data)) {
                continue;
            }

            $value = $data[$key] === null ? null : (int) $data[$key];

            if ($campaign !== null && $campaign->{$key} === $value) {
                continue;
            }

            if ($campaign !== null && ! $campaign->isDraft()) {
                $status = MarketingCampaign::STATUS_NAMES[$campaign->status];

                throw ValidationException::withMessages([$key => $campaign->isWaiting()
                    ? "It is {$status}: take it back to a draft to change this."
                    : "It is {$status}: this no longer changes."]);
            }

            $fields[$key] = $this->checked($workspace, $key, $value);
        }

        return $fields;
    }

    /** $value for $key, checked as the business's own: refused otherwise. */
    private function checked(Workspace $workspace, string $key, ?int $value): ?int
    {
        if ($key === 'location_id') {
            return $this->location($workspace, $value);
        }

        if ($value === null) {
            return null;
        }

        [$choices, $refused] = match ($key) {
            'audience_id'        => [$this->audiences->choices($workspace), 'Choose one of your audiences.'],
            'consent_purpose_id' => [$this->activePurposes($workspace), 'Choose one of your consent purposes that is switched on.'],
            'template_id'        => [$this->templates->choices($workspace), 'Choose one of your templates that is not inactive.'],
        };

        return $choices->contains('id', $value) ? $value : throw ValidationException::withMessages([$key => $refused]);
    }

    /** Where the campaign belongs: one of the user's locations, switched on - or the whole business, for a member who may use every location. */
    private function location(Workspace $workspace, ?int $id): ?int
    {
        if ($id === null) {
            return $this->access->locations() === null ? null : throw ValidationException::withMessages([
                'location_id' => 'Choose one of your locations: a campaign for the whole business is for those who may use every location.',
            ]);
        }

        $location = $this->locations->findFor($workspace, $id);

        return $location && $location->is_active && $this->access->usesLocation($id) ? $id : throw ValidationException::withMessages([
            'location_id' => 'Choose one of your locations that is switched on.',
        ]);
    }

    /** $tags trimmed, each once whatever its case, in their order: none when empty. */
    private function tags(array $tags): ?array
    {
        $kept = [];

        foreach ($tags as $tag) {
            $tag = trim((string) $tag);

            if ($tag !== '' && ! in_array(mb_strtolower($tag), array_map('mb_strtolower', $kept), true)) {
                $kept[] = $tag;
            }
        }

        return $kept === [] ? null : $kept;
    }

    /**
     * Whether $campaign may go out at $when: its audience, its consent purpose
     * switched on and its template active - and $when far enough ahead, or,
     * $approving, not past. Phase C3 adds the pre-send checks.
     */
    private function ready(Workspace $workspace, MarketingCampaign $campaign, CarbonImmutable $when, bool $approving): void
    {
        $errors = [];

        if ($campaign->audience === null) {
            $errors['audience_id'] = 'Choose its audience first.';
        }

        if ($campaign->purpose === null) {
            $errors['consent_purpose_id'] = 'Choose its consent purpose first.';
        } elseif (! $campaign->purpose->is_active) {
            $errors['consent_purpose_id'] = "Its consent purpose, {$campaign->purpose->name}, is switched off: choose another.";
        }

        if ($campaign->template === null) {
            $errors['template_id'] = 'Choose its template first.';
        } elseif ($campaign->template->status !== MarketingTemplate::ACTIVE) {
            $is = $campaign->template->status === MarketingTemplate::DRAFT ? 'a draft' : 'inactive';
            $errors['template_id'] = "Its template, {$campaign->template->name}, is {$is}: make it active first.";
        }

        if ($approving && ! $when->isFuture()) {
            $errors['send_time'] = "Its time, {$this->local($workspace, $when)}, has passed: send it back, so it is given a new one.";
        } elseif (! $approving && $when->lt(now()->addMinutes(MarketingCampaign::LEAD_MINUTES))) {
            $errors['send_time'] = 'Choose a time at least '.MarketingCampaign::LEAD_MINUTES.' minutes from now.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** Campaign $id, refused unless it awaits approval. */
    private function awaiting(Workspace $workspace, int $id): MarketingCampaign
    {
        $campaign = $this->find($workspace, $id);

        if ($campaign->status !== MarketingCampaign::AWAITING_APPROVAL) {
            throw ValidationException::withMessages(['status' => 'It is '.MarketingCampaign::STATUS_NAMES[$campaign->status].': it is not awaiting approval.']);
        }

        return $campaign;
    }

    /** Campaign $id, refused unless it is awaiting approval or scheduled. */
    private function waiting(Workspace $workspace, int $id): MarketingCampaign
    {
        $campaign = $this->find($workspace, $id);

        if (! $campaign->isWaiting()) {
            throw ValidationException::withMessages(['status' => 'It is '.MarketingCampaign::STATUS_NAMES[$campaign->status].': it is not waiting to go out.']);
        }

        return $campaign;
    }

    /**
     * Phase E3c: $data's repeat for $campaign - the fields that make it
     * recurring, from $when, or that make it go out once. Refused for one a
     * recurring campaign made; one that made campaigns stays recurring.
     *
     * @return array{repeat_every: ?int, repeat_unit: ?string, repeat_from: ?CarbonImmutable, repeat_until: ?string, repeat_times: ?int}
     */
    private function repeat(MarketingCampaign $campaign, array $data, CarbonImmutable $when): array
    {
        $made = (int) $campaign->repeat_made;

        if (blank($data['repeat_unit'] ?? null)) {
            return $made === 0 ? $this->once() : throw ValidationException::withMessages([
                'repeat_unit' => 'It went out '.$this->times($made).' as a recurring campaign: say how often it goes out.',
            ]);
        }

        if ($campaign->recurring_id !== null) {
            throw ValidationException::withMessages(['repeat_unit' => "It is one of {$campaign->recurring?->name}'s campaigns: it goes out once."]);
        }

        $times = isset($data['repeat_times']) ? (int) $data['repeat_times'] : null;

        if ($times !== null && $times <= $made) {
            throw ValidationException::withMessages(['repeat_times' => 'It went out '.$this->times($made).' already: choose more times than that.']);
        }

        return [
            'repeat_every' => (int) $data['repeat_every'],
            'repeat_unit'  => $data['repeat_unit'],
            'repeat_from'  => $when,
            'repeat_until' => $data['repeat_until'] ?? null,
            'repeat_times' => $times,
        ];
    }

    /** Phase E3c: no repeat - it goes out once. */
    private function once(): array
    {
        return ['repeat_every' => null, 'repeat_unit' => null, 'repeat_from' => null, 'repeat_until' => null, 'repeat_times' => null];
    }

    /** "once", "3 times". */
    private function times(int $count): string
    {
        return $count === 1 ? 'once' : "{$count} times";
    }

    /** Phase E3c: when recurring $campaign goes out - "every week from 20 Dec 2026, 10:00, until 31 Jan 2027" or ", 4 times". */
    private function recurs(Workspace $workspace, MarketingCampaign $campaign): string
    {
        return $campaign->every().' from '.$this->local($workspace, $campaign->repeat_from)
            .($campaign->repeat_until ? ', until '.$campaign->repeat_until->format('j M Y') : '')
            .($campaign->repeat_times ? ", {$campaign->repeat_times} times" : '');
    }

    /** A draft again: no time, nor approval asked or given - nor, since Phase E3c, a repeat. */
    private function unscheduled(): array
    {
        return [
            ...$this->once(),
            'status'         => MarketingCampaign::DRAFT,
            'send_method'    => null,
            'scheduled_for'  => null,
            'scheduled_by'   => null,
            'requested_by'   => null,
            'requested_at'   => null,
            'approved_by'    => null,
            'approved_at'    => null,
            'failure_reason' => null,
        ];
    }

    /** The business's consent purposes switched on. */
    private function activePurposes(Workspace $workspace): Collection
    {
        return $this->purposes->list($workspace)->where('is_active', true)->values();
    }

    /** Whether Settings make campaigns wait for approval. */
    private function approvalOn(Workspace $workspace): bool
    {
        return (bool) $this->marketing->show($workspace)['settings']->campaign_approval;
    }

    /** Whether the user's scheduling waits for approval: Settings ask for it, and they may not approve campaigns. */
    private function waitsForApproval(Workspace $workspace): bool
    {
        return $this->approvalOn($workspace) && ! $this->access->can('marketing.campaigns.approve');
    }

    /** $moment as the business reads it: "20 Dec 2026, 10:00". */
    private function local(Workspace $workspace, DateTimeInterface $moment): string
    {
        return CarbonImmutable::instance($moment)->setTimezone($this->calendar->timezone($workspace))->format('j M Y, H:i');
    }
}
