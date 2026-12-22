<?php

namespace App\Services\Api\Marketing;

use App\Models\User\FeedbackTemplate;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CrmOptionRepository;
use App\Repositories\User\FeedbackLinkRepository;
use App\Repositories\User\FeedbackTemplateRepository;
use App\Repositories\User\MarketingJourneyRepository;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Shared\ActivityLogService;
use App\Support\SettingChanges;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Doc 21 Phase I1a: Settings' Feedback Templates (21.31), under Marketing
 * Settings: added, changed, turned off and - never used - deleted. Changed,
 * a template's page changes for the requests still open too. Phase I2a: one
 * a link or a journey asks with is not deleted either.
 */
class FeedbackTemplateService
{
    use RefusesConflicts;

    public function __construct(
        protected FeedbackTemplateRepository $templates,
        protected CrmOptionRepository $options,
        protected MarketingEmailRenderer $renderer,
        protected FeedbackLinkRepository $links,
        protected MarketingJourneyRepository $journeys,
    ) {}

    public function index(Workspace $workspace): Collection
    {
        return $this->templates->getFor($workspace);
    }

    public function find(Workspace $workspace, int $id): FeedbackTemplate
    {
        return $this->templates->findFor($workspace, $id) ?? abort(404, 'Feedback template not found.');
    }

    /** A new template; $data is validated (see SaveFeedbackTemplateRequest). */
    public function create(Workspace $workspace, User $user, array $data): FeedbackTemplate
    {
        if ($this->templates->count($workspace) >= FeedbackTemplate::MAX_TEMPLATES) {
            throw ValidationException::withMessages(['name' => 'A business has up to '.FeedbackTemplate::MAX_TEMPLATES.' feedback templates: delete one you never used first.']);
        }

        $fields = $this->checked($workspace, $data);

        return DB::transaction(function () use ($workspace, $user, $fields) {
            $template = $this->templates->create([...$fields, 'workspace_id' => $workspace->id, 'created_by' => $user->id, 'updated_by' => $user->id]);
            ActivityLogService::record('created', "Added the feedback template \"{$template->name}\"", $template, ['source' => 'api']);

            return $this->find($workspace, $template->id);
        });
    }

    public function update(Workspace $workspace, User $user, int $id, array $data): FeedbackTemplate
    {
        $template = $this->find($workspace, $id);
        $fields   = $this->checked($workspace, $data, $template);

        return DB::transaction(function () use ($workspace, $user, $template, $fields) {
            $this->templates->update($template, [...$fields, 'updated_by' => $user->id]);
            ActivityLogService::record('updated', "Updated the feedback template \"{$template->name}\"", $template, ['source' => 'api', 'changes' => SettingChanges::of($template)]);

            return $this->find($workspace, $template->id);
        });
    }

    /** Template $id deleted - once it asked anyone, turned off instead. */
    public function delete(Workspace $workspace, int $id): void
    {
        $template = $this->find($workspace, $id);

        if ($this->templates->isUsed($template)) {
            $this->refuse('Customers were asked with it, so it stays. Turn it off instead.');
        }

        if ($link = $this->links->askingWith($template)) {
            $this->refuse("Its link \"{$link}\" asks with it. Delete that link first, or turn the template off instead.");
        }

        if ($journey = $this->journeys->askingWith($workspace, $template->id)) {
            $this->refuse("The journey \"{$journey}\" asks with it. Take it out of there first, or turn the template off instead.");
        }

        DB::transaction(function () use ($template) {
            $this->templates->delete($template);
            ActivityLogService::record('deleted', "Deleted the feedback template \"{$template->name}\"", $template, ['source' => 'api']);
        });
    }

    /** $data as $template - a new one for null - keeps it: its name its own, its purpose one of the business's, its variables known, its questions in their order. */
    private function checked(Workspace $workspace, array $data, ?FeedbackTemplate $template = null): array
    {
        $name    = trim($data['name']);
        $purpose = $this->options->findFor($workspace, (int) $data['purpose_id']);
        $unknown = array_diff($this->renderer->used($data['subject'], $data['message']), array_keys(FeedbackTemplate::VARIABLES));

        if ($this->templates->nameTaken($workspace, $name, $template?->id)) {
            throw ValidationException::withMessages(['name' => "Another feedback template is called {$name}."]);
        }

        // One switched off since stays with the template that has it.
        if ($purpose?->kind !== 'consent_purpose' || (! $purpose->is_active && $purpose->id !== $template?->purpose_id)) {
            throw ValidationException::withMessages(['purpose_id' => 'Choose one of your consent purposes that is on.']);
        }

        if ($unknown !== []) {
            $field = array_diff($this->renderer->used($data['subject']), array_keys(FeedbackTemplate::VARIABLES)) !== [] ? 'subject' : 'message';

            throw ValidationException::withMessages([$field => '{{'.reset($unknown).'}} is not a variable. Use '.implode(', ', array_map(fn (string $key) => '{{'.$key.'}}', array_keys(FeedbackTemplate::VARIABLES))).'.']);
        }

        return [
            'name'            => $name,
            'subject'         => trim($data['subject']),
            'message'         => trim($data['message']),
            'questions'       => array_values(array_intersect(array_keys(FeedbackTemplate::QUESTIONS), $data['questions'])),
            'allow_anonymous' => (bool) $data['allow_anonymous'],
            'purpose_id'      => $purpose->id,
            'agreed_only'     => (bool) $data['agreed_only'],
            'valid_days'      => (int) $data['valid_days'],
            'thanks'          => filled($data['thanks'] ?? null) ? trim($data['thanks']) : null,
            'is_active'       => (bool) $data['is_active'],
        ];
    }
}
