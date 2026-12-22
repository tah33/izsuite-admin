<?php

namespace App\Services\Api\Marketing;

use App\Models\User\FeedbackLink;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\FeedbackLinkRepository;
use App\Repositories\User\FeedbackTemplateRepository;
use App\Repositories\User\LocationRepository;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Shared\ActivityLogService;
use App\Support\SettingChanges;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Doc 21 Phase I2a: Settings' Feedback Links (21.29), under Marketing
 * Settings: a feedback template's page for whoever opens its address - on a
 * receipt, or as a QR code at the counter of one of the locations. Its
 * address stays the same whatever else changes, as it may be printed. One
 * that feedback came through is turned off, not deleted.
 */
class FeedbackLinkService
{
    use RefusesConflicts;

    public function __construct(
        protected FeedbackLinkRepository $links,
        protected FeedbackTemplateRepository $templates,
        protected LocationRepository $locations,
    ) {}

    public function index(Workspace $workspace): Collection
    {
        return $this->links->getFor($workspace);
    }

    public function find(Workspace $workspace, int $id): FeedbackLink
    {
        return $this->links->findFor($workspace, $id) ?? abort(404, 'Feedback link not found.');
    }

    /** A new link; $data is validated (see SaveFeedbackLinkRequest). */
    public function create(Workspace $workspace, User $user, array $data): FeedbackLink
    {
        if ($this->links->count($workspace) >= FeedbackLink::MAX_LINKS) {
            throw ValidationException::withMessages(['name' => 'A business has up to '.FeedbackLink::MAX_LINKS.' feedback links: delete one no one used first.']);
        }

        $fields = $this->checked($workspace, $data);

        return DB::transaction(function () use ($workspace, $user, $fields) {
            $link = $this->links->create([...$fields, 'workspace_id' => $workspace->id, 'code' => $this->code(), 'created_by' => $user->id, 'updated_by' => $user->id]);
            ActivityLogService::record('created', "Added the feedback link \"{$link->name}\"", $link, ['source' => 'api']);

            return $this->find($workspace, $link->id);
        });
    }

    public function update(Workspace $workspace, User $user, int $id, array $data): FeedbackLink
    {
        $link   = $this->find($workspace, $id);
        $fields = $this->checked($workspace, $data, $link);

        return DB::transaction(function () use ($workspace, $user, $link, $fields) {
            $this->links->update($link, [...$fields, 'updated_by' => $user->id]);
            ActivityLogService::record('updated', "Updated the feedback link \"{$link->name}\"", $link, ['source' => 'api', 'changes' => SettingChanges::of($link)]);

            return $this->find($workspace, $link->id);
        });
    }

    /** Link $id deleted - once feedback came through it, turned off instead. */
    public function delete(Workspace $workspace, int $id): void
    {
        $link = $this->find($workspace, $id);

        if ($link->answers_count > 0) {
            $this->refuse('Feedback came through it, so it stays. Turn it off instead.');
        }

        DB::transaction(function () use ($link) {
            $this->links->delete($link);
            ActivityLogService::record('deleted', "Deleted the feedback link \"{$link->name}\"", $link, ['source' => 'api']);
        });
    }

    /** $data as $link - a new one for null - keeps it: its name its own, its template one that is on, its location one that is switched on or the whole business. */
    private function checked(Workspace $workspace, array $data, ?FeedbackLink $link = null): array
    {
        $name     = trim($data['name']);
        $template = $this->templates->findFor($workspace, (int) $data['template_id']);
        $location = isset($data['location_id']) ? $this->locations->findFor($workspace, (int) $data['location_id']) : null;

        if ($this->links->nameTaken($workspace, $name, $link?->id)) {
            throw ValidationException::withMessages(['name' => "Another feedback link is called {$name}."]);
        }

        // One turned off since stays with the link that has it; so does a location.
        if ($template === null || (! $template->is_active && $template->id !== $link?->template_id)) {
            throw ValidationException::withMessages(['template_id' => 'Choose one of your feedback templates that is on.']);
        }

        if (isset($data['location_id']) && ($location === null || (! $location->is_active && $location->id !== $link?->location_id))) {
            throw ValidationException::withMessages(['location_id' => 'Choose one of your locations that is switched on.']);
        }

        return [
            'name'        => $name,
            'template_id' => $template->id,
            'location_id' => $location?->id,
            'is_active'   => (bool) $data['is_active'],
        ];
    }

    /** An address no other link has. */
    private function code(): string
    {
        do {
            $code = Str::random(FeedbackLink::CODE_LENGTH);
        } while ($this->links->codeTaken($code));

        return $code;
    }
}
