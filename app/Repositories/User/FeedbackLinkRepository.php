<?php

namespace App\Repositories\User;

use App\Models\User\FeedbackLink;
use App\Models\User\FeedbackTemplate;
use App\Models\User\Workspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/** Doc 21 Phase I2a: the queries on feedback templates' own links (21.29). */
class FeedbackLinkRepository
{
    private const SHOWN_WITH = ['template:id,name,is_active', 'location:id,name'];

    /** $workspace's links by name, those turned off last, each with how many answers came through it. */
    public function getFor(Workspace $workspace): Collection
    {
        return FeedbackLink::query()
            ->where('workspace_id', $workspace->id)
            ->with(self::SHOWN_WITH)
            ->withCount('answers')
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    public function findFor(Workspace $workspace, int $id): ?FeedbackLink
    {
        return FeedbackLink::query()->where('workspace_id', $workspace->id)->with(self::SHOWN_WITH)->withCount('answers')->find($id);
    }

    /** The link whose address has $code, with its template and business; none for a code never made. */
    public function findByCode(string $code): ?FeedbackLink
    {
        return FeedbackLink::query()->with(['template', 'workspace'])->where('code', $code)->first();
    }

    public function count(Workspace $workspace): int
    {
        return FeedbackLink::query()->where('workspace_id', $workspace->id)->count();
    }

    /** Whether another of the business's links has $name, whatever its case. */
    public function nameTaken(Workspace $workspace, string $name, ?int $except = null): bool
    {
        return FeedbackLink::query()
            ->where('workspace_id', $workspace->id)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->when($except !== null, fn (Builder $query) => $query->whereKeyNot($except))
            ->exists();
    }

    public function codeTaken(string $code): bool
    {
        return FeedbackLink::query()->where('code', $code)->exists();
    }

    /** The name of a link that asks with $template - none when none does. */
    public function askingWith(FeedbackTemplate $template): ?string
    {
        return FeedbackLink::query()->where('template_id', $template->id)->orderBy('name')->value('name');
    }

    public function create(array $data): FeedbackLink
    {
        return FeedbackLink::query()->create($data);
    }

    public function update(FeedbackLink $link, array $data): void
    {
        $link->update($data);
    }

    public function delete(FeedbackLink $link): void
    {
        $link->delete();
    }
}
