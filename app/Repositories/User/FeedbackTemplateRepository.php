<?php

namespace App\Repositories\User;

use App\Models\User\CrmOption;
use App\Models\User\FeedbackTemplate;
use App\Models\User\Workspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/** Doc 21 Phase I1a: the queries on feedback templates (21.31). */
class FeedbackTemplateRepository
{
    /** $workspace's templates by name, those turned off last, each with how many requests it made. */
    public function getFor(Workspace $workspace): Collection
    {
        return FeedbackTemplate::query()
            ->where('workspace_id', $workspace->id)
            ->withCount('requests')
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    /** Those that may ask, by name, with the purpose each keeps to. */
    public function activeFor(Workspace $workspace): Collection
    {
        return FeedbackTemplate::query()
            ->where('workspace_id', $workspace->id)
            ->where('is_active', true)
            ->with('purpose:id,name')
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    public function findFor(Workspace $workspace, int $id): ?FeedbackTemplate
    {
        return FeedbackTemplate::query()
            ->where('workspace_id', $workspace->id)
            ->with(['workspace', 'purpose:id,name'])
            ->withCount('requests')
            ->find($id);
    }

    public function count(Workspace $workspace): int
    {
        return FeedbackTemplate::query()->where('workspace_id', $workspace->id)->count();
    }

    /** Whether another of the business's templates has $name, whatever its case. */
    public function nameTaken(Workspace $workspace, string $name, ?int $except = null): bool
    {
        return FeedbackTemplate::query()
            ->where('workspace_id', $workspace->id)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->when($except !== null, fn (Builder $query) => $query->whereKeyNot($except))
            ->exists();
    }

    /** What $workspace's templates $ids are called, by id. */
    public function namesFor(Workspace $workspace, array $ids): array
    {
        return $ids ? FeedbackTemplate::query()->where('workspace_id', $workspace->id)->whereIn('id', $ids)->pluck('name', 'id')->all() : [];
    }

    public function create(array $data): FeedbackTemplate
    {
        return FeedbackTemplate::query()->create($data);
    }

    public function update(FeedbackTemplate $template, array $data): void
    {
        $template->update($data);
    }

    public function delete(FeedbackTemplate $template): void
    {
        $template->delete();
    }

    /** Whether anyone was asked with it, or answered: it is then turned off, not deleted. */
    public function isUsed(FeedbackTemplate $template): bool
    {
        return $template->requests()->exists() || $template->answers()->exists();
    }

    /** Whether a template keeps to $purpose: it is then switched off, not deleted. */
    public function usesPurpose(CrmOption $purpose): bool
    {
        return FeedbackTemplate::query()->where('purpose_id', $purpose->id)->exists();
    }
}
