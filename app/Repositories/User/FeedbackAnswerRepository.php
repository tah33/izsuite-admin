<?php

namespace App\Repositories\User;

use App\Models\User\Contact;
use App\Models\User\FeedbackAnswer;
use App\Models\User\Workspace;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/** Doc 21 Phase I1a: the queries on the feedback customers gave (21.29), and its scores. */
class FeedbackAnswerRepository
{
    public const PER_PAGE = 25;

    /** A page of $workspace's answers, the latest first, as $filters narrow them (see filtered()). */
    public function list(Workspace $workspace, array $filters, int $page): LengthAwarePaginator
    {
        return $this->filtered($workspace, $filters)
            ->with(['contact:id,name', 'template:id,name', 'location:id,name', 'link:id,name'])
            ->orderByDesc('answered_on')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);
    }

    public function findFor(Workspace $workspace, int $id): ?FeedbackAnswer
    {
        return FeedbackAnswer::query()
            ->where('workspace_id', $workspace->id)
            ->with(['contact:id,name,email,phone', 'template:id,name', 'location:id,name', 'follower:id,first_name,last_name', 'link:id,name'])
            ->find($id);
    }

    public function create(array $data): FeedbackAnswer
    {
        return FeedbackAnswer::query()->create($data);
    }

    /** An answer without a name: made at the start of its day, as its hour would tell whose it is. */
    public function createAnonymous(array $data): FeedbackAnswer
    {
        $answer             = new FeedbackAnswer($data);
        $answer->timestamps = false;
        $answer->forceFill(['created_at' => $data['answered_on'], 'updated_at' => $data['answered_on']])->save();
        $answer->timestamps = true;

        return $answer;
    }

    public function update(FeedbackAnswer $answer, array $data): void
    {
        $answer->update($data);
    }

    /** Whether $contact ever gave feedback in their name: they are then deactivated, not deleted. */
    public function usesContact(Contact $contact): bool
    {
        return FeedbackAnswer::query()->where('contact_id', $contact->id)->exists();
    }

    /**
     * The figures $workspace's answers come to, as $filters narrow them: how
     * many there are, by mood and without a name; how many gave each score,
     * and what it takes to work it out - the ratings' sum and each star's
     * count, those satisfied (4 or 5), those who would recommend it (9 or
     * 10) and those who would not (0 to 6); and how many wait for someone to
     * get back to them.
     *
     * @return array<string, int>
     */
    public function figures(Workspace $workspace, array $filters): array
    {
        $count = fn (string $when) => "SUM(CASE WHEN {$when} THEN 1 ELSE 0 END)";
        $row   = $this->filtered($workspace, $filters)->toBase()
            ->selectRaw('COUNT(*) AS answers')
            ->selectRaw($count('is_anonymous = 1').' AS anonymous')
            ->selectRaw($count("mood = 'positive'").' AS positive')
            ->selectRaw($count("mood = 'neutral'").' AS neutral')
            ->selectRaw($count("mood = 'negative'").' AS negative')
            ->selectRaw('COUNT(rating) AS rated, SUM(rating) AS rating_sum')
            ->selectRaw(collect(range(1, FeedbackAnswer::TOP['rating']))->map(fn (int $stars) => $count("rating = {$stars}")." AS stars_{$stars}")->implode(', '))
            ->selectRaw('COUNT(csat) AS csat_count, '.$count('csat >= '.FeedbackAnswer::GOOD['csat']).' AS satisfied')
            ->selectRaw('COUNT(nps) AS nps_count, '.$count('nps >= '.FeedbackAnswer::GOOD['nps']).' AS promoters, '.$count('nps <= '.FeedbackAnswer::BAD['nps']).' AS detractors')
            ->selectRaw($count("(contact_id IS NOT NULL OR given_contact IS NOT NULL) AND followed_up_at IS NULL AND (may_contact = 1 OR (mood = 'negative' AND may_contact IS NULL))").' AS to_follow_up')
            ->first();

        return array_map('intval', (array) $row);
    }

    /**
     * $workspace's answers at the locations of $filters['location_ids'] -
     * and location_id's alone, with it - by template, what they are about,
     * contact, mood and what they came through, from and to a day, those a
     * follow-up waits on or was done for, and by their words, the name of
     * the contact or of who gave them, or what they name.
     */
    private function filtered(Workspace $workspace, array $filters): Builder
    {
        $search = $filters['search'] ?? null;

        return FeedbackAnswer::query()
            ->where('workspace_id', $workspace->id)
            ->atLocations($filters['location_ids'])
            ->when($filters['location_id'] ?? null, fn (Builder $query, $id) => $query->where('location_id', (int) $id))
            ->when($filters['template_id'] ?? null, fn (Builder $query, $id) => $query->where('template_id', (int) $id))
            ->when($filters['about'] ?? null, fn (Builder $query, string $about) => $query->where('about', $about))
            ->when($filters['contact_id'] ?? null, fn (Builder $query, $id) => $query->where('contact_id', (int) $id))
            // Phase I3a: of a customer group's customers - no one's when anonymous.
            ->when($filters['group_id'] ?? null, fn (Builder $query, $id) => $query->whereIn('contact_id', CustomerGroupRepository::contactsOf((int) $id)))
            ->when($filters['source'] ?? null, fn (Builder $query, string $source) => $query->where('source', $source))
            ->when($filters['mood'] ?? null, fn (Builder $query, string $mood) => $query->where('mood', $mood))
            ->when($filters['from'] ?? null, fn (Builder $query, string $day) => $query->whereDate('answered_on', '>=', $day))
            ->when($filters['to'] ?? null, fn (Builder $query, string $day) => $query->whereDate('answered_on', '<=', $day))
            ->when($filters['follow_up'] ?? null, fn (Builder $query, string $state) => $state === 'done' ? $query->whereNotNull('followed_up_at') : $this->waiting($query))
            ->when(filled($search), function (Builder $query) use ($search) {
                $like = '%'.addcslashes(trim($search), '%_\\').'%';

                $query->where(fn (Builder $query) => $query->where('comment', 'like', $like)
                    ->orWhere('subject_label', 'like', $like)
                    ->orWhere('given_name', 'like', $like)
                    ->orWhere('given_contact', 'like', $like)
                    ->orWhereHas('contact', fn (Builder $query) => $query->where('name', 'like', $like)));
            });
    }

    /** Those someone should get back to, as FeedbackAnswer::wantsFollowUp() says it for one. */
    private function waiting(Builder $query): Builder
    {
        return $query->where(fn (Builder $query) => $query->whereNotNull('contact_id')->orWhereNotNull('given_contact'))
            ->whereNull('followed_up_at')
            ->where(fn (Builder $query) => $query->where('may_contact', true)
                ->orWhere(fn (Builder $query) => $query->where('mood', FeedbackAnswer::NEGATIVE)->whereNull('may_contact')));
    }
}
