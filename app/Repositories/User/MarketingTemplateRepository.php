<?php

namespace App\Repositories\User;

use App\Models\User\MarketingTemplate;
use App\Models\User\MarketingTemplateVersion;
use App\Models\User\Workspace;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * Doc 21 Phase C1a: the business's e-mail templates and their versions - a
 * version per change of a language, never changed once saved, so the latest
 * of each language is the one with the highest id.
 */
class MarketingTemplateRepository
{
    public const PER_PAGE = 25;

    /** A page of $workspace's templates, by name - those whose name has $search and with $status, if given - with who changed each last. */
    public function list(Workspace $workspace, ?string $search, ?string $status, int $page): LengthAwarePaginator
    {
        return MarketingTemplate::query()
            ->where('workspace_id', $workspace->id)
            ->when(filled($search), fn ($query) => $query->where('name', 'like', '%'.addcslashes(trim($search), '%_\\').'%'))
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->with('updater:id,first_name,last_name')
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);
    }

    /** The languages each of $templateIds is written in: [template id => [codes]]. */
    public function languagesOf(array $templateIds): array
    {
        if ($templateIds === []) {
            return [];
        }

        return MarketingTemplateVersion::query()
            ->whereIn('template_id', $templateIds)
            ->select(['template_id', 'language'])
            ->groupBy('template_id', 'language')
            ->orderBy('language')
            ->get()
            ->groupBy('template_id')
            ->map(fn (Collection $rows) => $rows->pluck('language')->all())
            ->all();
    }

    public function findFor(Workspace $workspace, int $id): ?MarketingTemplate
    {
        return MarketingTemplate::query()->where('workspace_id', $workspace->id)->with('updater:id,first_name,last_name')->find($id);
    }

    /** Doc 21 Phase C2a: $workspace's templates a campaign may take - those not inactive - by name. */
    public function choices(Workspace $workspace): Collection
    {
        return MarketingTemplate::query()
            ->where('workspace_id', $workspace->id)
            ->where('status', '!=', MarketingTemplate::INACTIVE)
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name', 'status']);
    }

    /** Whether another of $workspace's templates is named $name, whatever its case. */
    public function nameTaken(Workspace $workspace, string $name, ?int $except = null): bool
    {
        return MarketingTemplate::query()
            ->where('workspace_id', $workspace->id)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))
            ->exists();
    }

    public function create(array $data): MarketingTemplate
    {
        return MarketingTemplate::create($data);
    }

    public function update(MarketingTemplate $template, array $data): void
    {
        $template->update($data);
    }

    /** $template changed by $userId now - one of its languages written or removed. */
    public function touchBy(MarketingTemplate $template, int $userId): void
    {
        $template->forceFill(['updated_by' => $userId])->touch();
    }

    public function delete(MarketingTemplate $template): void
    {
        $template->delete();
    }

    /** The latest version of each of $template's languages, its first language first, then the others by code. */
    public function latestVersions(MarketingTemplate $template): Collection
    {
        return MarketingTemplateVersion::query()
            ->whereIn('id', fn ($query) => $query->selectRaw('MAX(id)')->from('marketing_template_versions')->where('template_id', $template->id)->groupBy('language'))
            ->with('author:id,first_name,last_name')
            ->get()
            ->sortBy(fn (MarketingTemplateVersion $version) => [$version->language === $template->default_language ? 0 : 1, $version->language])
            ->values();
    }

    public function latestVersion(MarketingTemplate $template, string $language): ?MarketingTemplateVersion
    {
        return $template->versions()->where('language', $language)->orderByDesc('version')->first();
    }

    public function createVersion(array $data): MarketingTemplateVersion
    {
        return MarketingTemplateVersion::create($data);
    }

    /** $language's versions of $template saved: none removes the language. */
    public function deleteLanguage(MarketingTemplate $template, string $language): int
    {
        return $template->versions()->where('language', $language)->delete();
    }

    /** A page of $template's versions of $language, newest first, without their message. */
    public function versions(MarketingTemplate $template, string $language, int $page): LengthAwarePaginator
    {
        return $template->versions()
            ->where('language', $language)
            ->select(['id', 'template_id', 'language', 'version', 'subject', 'created_by', 'created_at'])
            ->with('author:id,first_name,last_name')
            ->orderByDesc('version')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);
    }

    public function findVersion(MarketingTemplate $template, int $id): ?MarketingTemplateVersion
    {
        return $template->versions()->with('author:id,first_name,last_name')->find($id);
    }
}
