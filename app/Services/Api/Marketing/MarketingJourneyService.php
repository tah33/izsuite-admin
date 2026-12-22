<?php

namespace App\Services\Api\Marketing;

use App\Models\User\MarketingJourney;
use App\Models\User\MarketingJourneyEnrolment;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerGroupRepository;
use App\Repositories\User\FeedbackRequestRepository;
use App\Repositories\User\FeedbackTemplateRepository;
use App\Repositories\User\LocationRepository;
use App\Repositories\User\MarketingJourneyEnrolmentRepository;
use App\Repositories\User\MarketingJourneyRepository;
use App\Repositories\User\MarketingTemplateRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\LocationAccess;
use App\Services\Shared\WorkspaceAccess;
use App\Services\User\Apps\WorkspaceApps;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Doc 21 Phase E1: the engagement journeys (21.19) - listed and seen with
 * View Marketing; added, changed, made active, paused, resumed, completed,
 * archived and deleted under Manage Journeys. A draft changes as a whole;
 * from its activation only its name and notes do. Made active - or resumed
 * - it enters contacts on what happens from then; completed, it enters none
 * while those in it finish; archived, those still in it leave. Phase E3a:
 * another app's trigger chosen, and made active, only while that app is on;
 * who went in listed with the cart or subscription that entered them.
 */
class MarketingJourneyService
{
    public function __construct(
        protected MarketingJourneyRepository $journeys,
        protected MarketingJourneyEnrolmentRepository $enrolments,
        protected MarketingJourneySteps $steps,
        protected MarketingTemplateRepository $templates,
        protected MarketingConsentPurposeService $purposes,
        protected CustomerGroupRepository $groups,
        protected LocationRepository $locations,
        protected WorkspaceAccess $access,
        protected LocationAccess $locationAccess,
        protected MarketingJourneySubjects $subjects,
        protected FeedbackTemplateRepository $feedbackTemplates,
        protected FeedbackRequestRepository $requests,
    ) {}

    /** A page of the journeys at the locations the user may use; $filters are validated (see ListMarketingJourneysRequest). */
    public function list(Workspace $workspace, array $filters): LengthAwarePaginator
    {
        return $this->journeys->list($workspace, [...$filters, 'location_ids' => $this->access->locations()], (int) ($filters['page'] ?? 1));
    }

    /** What a journey is made from: its triggers and steps, and the templates, consent purposes, customer groups and locations to choose from. */
    public function options(Workspace $workspace): array
    {
        $every = $this->access->locations() === null;

        return [
            'templates'      => $this->templates->choices($workspace),
            'purposes'       => $this->purposes->list($workspace)->where('is_active', true)->values(),
            'groups'         => $this->groups->list($workspace, null),
            'locations'      => $this->locations->activeFor($workspace)->filter(fn ($location) => $this->access->usesLocation($location->id))->values(),
            'location_id'    => $every ? null : $this->locationAccess->defaultFor($workspace),
            'whole_business' => $every,
            'triggers'       => $this->triggers($workspace),
            ...$this->steps->loyaltyChoices($workspace),
            'feedback_templates' => $this->feedbackTemplates->activeFor($workspace),
        ];
    }

    /** Journey $id, with what its e-mails and its requests for feedback did - and, for another app's trigger, whether that app is off. */
    public function find(Workspace $workspace, int $id): MarketingJourney
    {
        $journey = $this->journeys->findFor($workspace, $id) ?? abort(404, 'Journey not found.');
        $app     = $journey->triggerApp();

        return $journey
            ->setRelation('emailCounts', $this->journeys->emailCounts($journey->steps->pluck('campaign_id')->filter()->values()->all()))
            ->setRelation('feedbackCounts', $journey->steps->whereNotNull('feedback_template_id')->isEmpty() ? [] : $this->requests->countsIn($journey))
            ->setRelation('triggerAppOff', $app !== null && ! WorkspaceApps::for($workspace)->has($app));
    }

    /** A page of who went into journey $id, each with the cart or subscription that entered them; $filters are validated (see ListMarketingJourneyEnrolmentsRequest). */
    public function enrolments(Workspace $workspace, int $id, array $filters): LengthAwarePaginator
    {
        $journey = $this->find($workspace, $id);
        $page    = $this->enrolments->page($journey, $filters, (int) ($filters['page'] ?? 1));

        $this->subjects->describe($journey, $page->getCollection());

        return $page;
    }

    /** A new journey, a draft; $data is validated (see SaveMarketingJourneyRequest). */
    public function create(Workspace $workspace, User $user, array $data): MarketingJourney
    {
        if (! array_key_exists('location_id', $data)) {
            $data['location_id'] = $this->access->locations() === null ? null : $this->locationAccess->defaultFor($workspace);
        }

        $fields = $this->fields($workspace, $data, null);
        $steps  = $this->steps->rows($workspace, $data['steps'] ?? [], $data['trigger']);

        return DB::transaction(function () use ($workspace, $user, $fields, $steps) {
            $journey = $this->journeys->create([...$fields, 'workspace_id' => $workspace->id, 'status' => MarketingJourney::DRAFT, 'created_by' => $user->id, 'updated_by' => $user->id]);
            $this->journeys->replaceSteps($journey, $steps);

            ActivityLogService::record('created', "Added journey {$journey->name}", $journey, ['source' => 'api']);

            return $this->find($workspace, $journey->id);
        });
    }

    /** Journey $id changed: a draft as a whole, else only its name and notes. */
    public function update(Workspace $workspace, User $user, int $id, array $data): MarketingJourney
    {
        $journey = $this->find($workspace, $id);

        if ($journey->status === MarketingJourney::ARCHIVED) {
            throw ValidationException::withMessages(['status' => 'It is archived: it no longer changes.']);
        }

        $fields = $this->fields($workspace, $data, $journey);
        $steps  = array_key_exists('steps', $data) && $journey->isDraft() ? $this->steps->rows($workspace, $data['steps'], $data['trigger'] ?? $journey->trigger) : null;

        if (array_key_exists('steps', $data) && ! $journey->isDraft()) {
            throw ValidationException::withMessages(['steps' => 'It is '.MarketingJourney::STATUS_NAMES[$journey->status].': its steps no longer change.']);
        }

        return DB::transaction(function () use ($workspace, $user, $journey, $fields, $steps) {
            $this->journeys->update($journey, [...$fields, 'updated_by' => $user->id]);

            if ($steps !== null) {
                $this->journeys->replaceSteps($journey, $steps);
            }

            ActivityLogService::record('updated', "Changed journey {$journey->name}", $journey, ['source' => 'api']);

            return $this->find($workspace, $journey->id);
        });
    }

    /** Draft journey $id deleted, with its steps. */
    public function delete(Workspace $workspace, int $id): void
    {
        $journey = $this->find($workspace, $id);

        if (! $journey->isDraft()) {
            throw ValidationException::withMessages(['status' => 'It is '.MarketingJourney::STATUS_NAMES[$journey->status].': it is kept, with its history. Archive it instead.']);
        }

        DB::transaction(function () use ($journey) {
            $this->journeys->delete($journey);

            ActivityLogService::record('deleted', "Deleted journey {$journey->name}", $journey, ['source' => 'api']);
        });
    }

    /** Draft journey $id made active - its checks passing - entering contacts on what happens from now. */
    public function activate(Workspace $workspace, User $user, int $id): MarketingJourney
    {
        $journey = $this->inStatus($workspace, $id, [MarketingJourney::DRAFT], 'Only a draft is made active.');
        $this->steps->ready($journey);

        return $this->change($workspace, $user, $journey, ['status' => MarketingJourney::ACTIVE, 'checked_until' => now()], "Made journey {$journey->name} active", function () use ($journey, $user) {
            $this->steps->campaigns($journey, $user);
        });
    }

    /** Active journey $id paused: no one enters it, and those in it wait where they are. */
    public function pause(Workspace $workspace, User $user, int $id): MarketingJourney
    {
        $journey = $this->inStatus($workspace, $id, [MarketingJourney::ACTIVE], 'Only an active journey is paused.');

        return $this->change($workspace, $user, $journey, ['status' => MarketingJourney::PAUSED], "Paused journey {$journey->name}");
    }

    /** Paused journey $id active again: what happened while it was paused does not enter it. */
    public function resume(Workspace $workspace, User $user, int $id): MarketingJourney
    {
        $journey = $this->inStatus($workspace, $id, [MarketingJourney::PAUSED], 'Only a paused journey is resumed.');

        return $this->change($workspace, $user, $journey, ['status' => MarketingJourney::ACTIVE, 'checked_until' => now()], "Resumed journey {$journey->name}");
    }

    /** Journey $id completed: no one else enters it, while those in it finish. */
    public function complete(Workspace $workspace, User $user, int $id): MarketingJourney
    {
        $journey = $this->inStatus($workspace, $id, [MarketingJourney::ACTIVE, MarketingJourney::PAUSED], 'Only an active or paused journey is completed.');

        return $this->change($workspace, $user, $journey, ['status' => MarketingJourney::COMPLETED, 'ended_at' => now()], "Completed journey {$journey->name}");
    }

    /** Draft or completed journey $id archived: kept, read only - those still in it leave it. */
    public function archive(Workspace $workspace, User $user, int $id): MarketingJourney
    {
        $journey = $this->inStatus($workspace, $id, [MarketingJourney::DRAFT, MarketingJourney::COMPLETED], 'Complete it first: only a draft or a completed journey is archived.');

        return $this->change($workspace, $user, $journey, ['status' => MarketingJourney::ARCHIVED], "Archived journey {$journey->name}", function () use ($journey) {
            $this->enrolments->exitAll($journey, MarketingJourneyEnrolment::JOURNEY_ARCHIVED);
        });
    }

    /** Marketing turned off (21.37): $workspace's active journeys paused, each logged. */
    public function pauseAll(Workspace $workspace): int
    {
        return DB::transaction(function () use ($workspace) {
            $paused = $this->journeys->pauseActive($workspace);

            foreach ($paused as $journey) {
                ActivityLogService::record('updated', "Paused journey {$journey->name}: Marketing was turned off", $journey, ['source' => 'api']);
            }

            return $paused->count();
        });
    }

    /** $journey given $fields, and $also done, at once - unless its status changed meanwhile. */
    private function change(Workspace $workspace, User $user, MarketingJourney $journey, array $fields, string $what, ?\Closure $also = null): MarketingJourney
    {
        return DB::transaction(function () use ($workspace, $user, $journey, $fields, $what, $also) {
            if ($this->journeys->locked($journey)?->status !== $journey->status) {
                throw ValidationException::withMessages(['status' => 'It changed meanwhile: look at it again.']);
            }

            $this->journeys->update($journey, [...$fields, 'updated_by' => $user->id]);

            if ($also) {
                $also();
            }

            ActivityLogService::record('updated', $what, $journey, ['source' => 'api']);

            return $this->find($workspace, $journey->id);
        });
    }

    /** Journey $id, refused unless in one of $statuses. */
    private function inStatus(Workspace $workspace, int $id, array $statuses, string $not): MarketingJourney
    {
        $journey = $this->find($workspace, $id);

        return in_array($journey->status, $statuses, true) ? $journey : throw ValidationException::withMessages(['status' => $not]);
    }

    /**
     * $data's fields for $journey - none for a new one: its name and notes
     * always; the rest while a draft. Where it belongs is one of the user's
     * locations, or the whole business for those who may use every one.
     */
    private function fields(Workspace $workspace, array $data, ?MarketingJourney $journey): array
    {
        $fields = [];

        if (array_key_exists('name', $data)) {
            $fields['name'] = trim($data['name']);
        }

        if (array_key_exists('notes', $data)) {
            $fields['notes'] = filled($data['notes']) ? trim($data['notes']) : null;
        }

        foreach (['location_id', 'trigger', 'trigger_days', 'allow_reentry', 'exit_condition'] as $key) {
            if (! array_key_exists($key, $data)) {
                continue;
            }

            $value = match ($key) {
                'location_id', 'trigger_days' => $data[$key] === null ? null : (int) $data[$key],
                'allow_reentry'               => (bool) $data[$key],
                default                       => $data[$key] ?: null,
            };

            if ($journey !== null && $journey->{$key} === $value) {
                continue;
            }

            if ($journey !== null && ! $journey->isDraft()) {
                throw ValidationException::withMessages([$key => 'It is '.MarketingJourney::STATUS_NAMES[$journey->status].': this no longer changes.']);
            }

            $fields[$key] = $key === 'location_id' ? $this->location($workspace, $value) : $value;
        }

        // Phase E3a: another app's trigger only while that app is on.
        if (($app = MarketingJourney::TRIGGER_APPS[$fields['trigger'] ?? ''] ?? null) !== null && ! WorkspaceApps::for($workspace)->has($app)) {
            throw ValidationException::withMessages(['trigger' => MarketingJourney::TRIGGERS[$fields['trigger']].' needs the '.MarketingJourney::APP_NAMES[$app].' app: turn it on in the Apps Center first.']);
        }

        // No Purchase counts its days, a trial's end and a renewal their days before; the other triggers none.
        if (array_key_exists('trigger', $fields) && ! MarketingJourney::countsDays($fields['trigger'])) {
            $fields['trigger_days'] = null;
        }

        return $fields;
    }

    /** Where the journey belongs: one of the user's locations, switched on - or the whole business, for a member who may use every location. */
    private function location(Workspace $workspace, ?int $id): ?int
    {
        if ($id === null) {
            return $this->access->locations() === null ? null : throw ValidationException::withMessages([
                'location_id' => 'Choose one of your locations: a journey for the whole business is for those who may use every location.',
            ]);
        }

        $location = $this->locations->findFor($workspace, $id);

        return $location && $location->is_active && $this->access->usesLocation($id) ? $id : throw ValidationException::withMessages([
            'location_id' => 'Choose one of your locations that is switched on.',
        ]);
    }
    /** Phase E3a: the triggers a journey may be given now - another app's while that app is on. */
    private function triggers(Workspace $workspace): array
    {
        $apps = WorkspaceApps::for($workspace);

        return array_values(array_filter(array_keys(MarketingJourney::TRIGGERS), fn (string $trigger) => ($app = MarketingJourney::TRIGGER_APPS[$trigger] ?? null) === null || $apps->has($app)));
    }
}
