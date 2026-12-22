<?php

namespace App\Services\Api\Marketing;

use App\Models\User\FeedbackAnswer;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\FeedbackAnswerRepository;
use App\Repositories\User\FeedbackLinkRepository;
use App\Repositories\User\FeedbackTemplateRepository;
use App\Repositories\User\LocationRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\WorkspaceAccess;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * Doc 21 Phase I1a: the feedback a business was given (21.29), seen with View
 * Feedback at the locations its user may use: a page of it, one in full, what
 * it all comes to, and - under Ask for Feedback - what was done about one:
 * followed up, with a note, or to be looked at again.
 */
class FeedbackAnswerService
{
    public function __construct(
        protected FeedbackAnswerRepository $answers,
        protected FeedbackTemplateRepository $templates,
        protected LocationRepository $locations,
        protected FeedbackScores $scores,
        protected WorkspaceAccess $access,
        protected FeedbackLinkRepository $links,
    ) {}

    public function page(Workspace $workspace, array $filters): LengthAwarePaginator
    {
        return $this->answers->list($workspace, $this->here($filters), (int) ($filters['page'] ?? 1));
    }

    public function find(Workspace $workspace, int $id): FeedbackAnswer
    {
        return $this->answers->findFor($workspace, $id) ?? abort(404, 'Feedback not found.');
    }

    /** The scores, as FeedbackScores has them. */
    public function scores(Workspace $workspace, array $filters): array
    {
        return $this->scores->of($workspace, $this->here($filters));
    }

    /** What the lists may be narrowed by: every template, those turned off too, the locations the user may use, and - with links of their own - what the feedback came through. */
    public function options(Workspace $workspace): array
    {
        return [
            'templates' => $this->templates->getFor($workspace),
            'links'     => $this->links->count($workspace) > 0,
            'locations' => $this->locations->activeFor($workspace)->filter(fn ($location) => $this->access->usesLocation($location->id)),
        ];
    }

    /** Answer $id followed up, by $user, with $note - or, $done not, to be looked at again, its note gone. */
    public function followUp(Workspace $workspace, User $user, int $id, bool $done, ?string $note): FeedbackAnswer
    {
        $answer = $this->find($workspace, $id);
        $note   = trim((string) $note) ?: null;

        $this->answers->update($answer, $done ? [
            'followed_up_at' => $answer->followed_up_at ?? now(),
            'followed_up_by' => $answer->followed_up_at === null ? $user->id : $answer->followed_up_by,
            'follow_up_note' => $note,
        ] : ['followed_up_at' => null, 'followed_up_by' => null, 'follow_up_note' => null]);

        $whose = $answer->is_anonymous ? 'an anonymous customer' : ($answer->contact?->name ?? 'a customer');
        ActivityLogService::record('updated', $done ? "Followed up the feedback of {$whose}" : "Marked the feedback of {$whose} as not followed up", $answer, ['source' => 'api', ...($note !== null && $done ? ['note' => $note] : [])]);

        return $this->find($workspace, $id);
    }

    private function here(array $filters): array
    {
        return [...$filters, 'location_ids' => $this->access->locations()];
    }
}
