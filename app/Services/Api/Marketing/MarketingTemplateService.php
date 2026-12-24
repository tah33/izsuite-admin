<?php

namespace App\Services\Api\Marketing;

use App\Models\User\MarketingTemplate;
use App\Models\User\MarketingTemplateVersion;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\Admin\LanguageRepository;
use App\Repositories\User\ContactRepository;
use App\Repositories\User\MarketingCampaignMessageRepository;
use App\Repositories\User\MarketingCampaignRepository;
use App\Repositories\User\MarketingJourneyRepository;
use App\Repositories\User\MarketingTemplateRepository;
use App\Services\Shared\ActivityLogService;
use App\Support\RichText;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * E-mail templates (Doc 21 section 21.14, Phase C1a): written under Manage
 * Templates, seen and previewed with View Marketing - and, read only, while
 * Marketing is off. A template is added with its first language's subject
 * and message; each save of a language that changes them - or the fallbacks
 * of its variables - is that language's next version, the earlier ones kept
 * as they were. Its name, status and sender change on their own, no version.
 */
class MarketingTemplateService
{
    public function __construct(
        protected MarketingTemplateRepository $templates,
        protected MarketingEmailRenderer $renderer,
        protected ContactRepository $contacts,
        protected LanguageRepository $languages,
        protected MarketingSettingService $marketing,
        protected MarketingCampaignRepository $campaigns,
        protected MarketingCampaignMessageRepository $messages,
        protected MarketingJourneyRepository $journeys,
    ) {}

    /**
     * What a new template starts from (Phase C1b): Marketing's language - else
     * the business's - when izSuite offers it; and its sender, which a
     * template without its own goes out from.
     *
     * @return array{language: ?string, sender_name: string, reply_to: ?string}
     */
    public function options(Workspace $workspace): array
    {
        ['settings' => $settings, 'defaults' => $defaults] = $this->marketing->show($workspace);
        $language = $settings->default_language ?: $defaults['default_language'];
        $sender   = $this->marketing->senderOf($workspace);

        return [
            'language'    => $language && $this->languages->findActiveByCode($language) ? $language : null,
            'sender_name' => $sender['name'],
            'reply_to'    => $sender['reply_to'],
        ];
    }

    public function list(Workspace $workspace, array $filters): LengthAwarePaginator
    {
        $page = $this->templates->list($workspace, $filters['search'] ?? null, $filters['status'] ?? null, (int) ($filters['page'] ?? 1));

        $languages = $this->templates->languagesOf($page->getCollection()->modelKeys());
        $page->getCollection()->each(fn (MarketingTemplate $template) => $template->setAttribute('languages', $languages[$template->id] ?? []));

        return $page;
    }

    /** Template $id, with the latest version of each of its languages. */
    public function find(Workspace $workspace, int $id): MarketingTemplate
    {
        $template = $this->templates->findFor($workspace, $id) ?? abort(404, 'Template not found.');

        return $template->setRelation('latest', $this->templates->latestVersions($template));
    }

    /** A new template, a draft unless said otherwise, with version 1 of its first language; $data is validated (see SaveMarketingTemplateRequest). */
    public function create(Workspace $workspace, User $user, array $data): MarketingTemplate
    {
        $fields  = $this->fields($workspace, $data);
        $written = $this->written($data);

        return DB::transaction(function () use ($workspace, $user, $fields, $written, $data) {
            $template = $this->templates->create([
                ...$fields,
                'workspace_id'     => $workspace->id,
                'channel'          => MarketingTemplate::EMAIL,
                'status'           => $data['status'] ?? MarketingTemplate::DRAFT,
                'default_language' => $data['default_language'],
                'created_by'       => $user->id,
                'updated_by'       => $user->id,
            ]);

            $this->templates->createVersion([...$written, 'template_id' => $template->id, 'language' => $template->default_language, 'version' => 1, 'created_by' => $user->id]);

            ActivityLogService::record('created', "Added template {$template->name}", $template, ['source' => 'api', 'language' => $template->default_language]);

            return $this->find($workspace, $template->id);
        });
    }

    /** Template $id renamed, its status or sender changed: its versions stay as they are. */
    public function update(Workspace $workspace, User $user, int $id, array $data): MarketingTemplate
    {
        $template = $this->find($workspace, $id);
        $fields   = [...$this->fields($workspace, $data, $template->id), 'status' => $data['status'] ?? $template->status];
        $changed  = array_keys(array_filter($fields, fn ($value, string $key) => $template->{$key} !== $value, ARRAY_FILTER_USE_BOTH));

        // Nothing changed: nothing saved, nor logged.
        if ($changed === []) {
            ActivityLogService::skipForThisRequest();

            return $template;
        }

        // Phase C2a: a campaign waiting to go out keeps its template active.
        if ($template->status === MarketingTemplate::ACTIVE && $fields['status'] !== MarketingTemplate::ACTIVE) {
            $this->keptByCampaign($workspace, $template, 'status');
        }

        $before = $template->only(['name', 'status']);

        return DB::transaction(function () use ($workspace, $user, $template, $before, $fields, $changed) {
            $this->templates->update($template, [...$fields, 'updated_by' => $user->id]);

            $what = match (true) {
                in_array('name', $changed, true) => "Renamed template {$before['name']} to {$template->name}",
                $changed === ['status']          => "Made template {$template->name} ".MarketingTemplate::STATUS_NAMES[$template->status],
                default                          => "Updated template {$template->name}",
            };

            ActivityLogService::record('updated', $what, $template, ['source' => 'api', 'fields' => $changed, 'status_before' => $before['status']]);

            return $this->find($workspace, $template->id);
        });
    }

    /**
     * $language of template $id written: its next version when the subject,
     * message or fallbacks differ from the latest - the language added, when
     * it is new - else nothing; $data is validated (see
     * SaveMarketingTemplateLanguageRequest).
     */
    public function saveLanguage(Workspace $workspace, User $user, int $id, string $language, array $data): MarketingTemplate
    {
        $template = $this->find($workspace, $id);
        $written  = $this->written($data);
        $latest   = $this->templates->latestVersion($template, $language);

        if ($latest && $latest->subject === $written['subject'] && $latest->content === $written['content'] && ($latest->fallbacks ?? null) == $written['fallbacks']) {
            ActivityLogService::skipForThisRequest();

            return $template;
        }

        return DB::transaction(function () use ($workspace, $user, $template, $language, $written, $latest) {
            $version = $this->templates->createVersion([...$written, 'template_id' => $template->id, 'language' => $language, 'version' => ($latest?->version ?? 0) + 1, 'created_by' => $user->id]);
            $this->templates->touchBy($template, $user->id);

            $name = $this->languageName($language);
            $what = $latest ? "Saved version {$version->version} of template {$template->name} ({$name})" : "Added {$name} to template {$template->name}";

            ActivityLogService::record('updated', $what, $template, ['source' => 'api', 'language' => $language, 'version' => $version->version]);

            return $this->find($workspace, $template->id);
        });
    }

    /** $language - not the template's first - taken from template $id, with its versions. */
    public function removeLanguage(Workspace $workspace, User $user, int $id, string $language): MarketingTemplate
    {
        $template = $this->find($workspace, $id);
        $name     = $this->languageName($language);

        if ($language === $template->default_language) {
            throw ValidationException::withMessages(['language' => "The template is first written in {$name}: it keeps that language."]);
        }

        // Phase C3a: a language a campaign is going out in, or sent e-mails in, stays.
        $this->keptBySending($workspace, $template, 'language');

        if ($campaign = $this->messages->sentWith($workspace, $template, $language)) {
            throw ValidationException::withMessages(['language' => "Campaign {$campaign} sent e-mails in {$name}: it is kept, with its history."]);
        }

        if (! $template->latest->contains('language', $language)) {
            abort(404, "The template is not written in {$name}.");
        }

        return DB::transaction(function () use ($workspace, $user, $template, $language, $name) {
            $this->templates->deleteLanguage($template, $language);
            $this->templates->touchBy($template, $user->id);

            ActivityLogService::record('updated', "Removed {$name} from template {$template->name}", $template, ['source' => 'api', 'language' => $language]);

            return $this->find($workspace, $template->id);
        });
    }

    /** Template $id deleted, with its versions. */
    public function delete(Workspace $workspace, int $id): void
    {
        $template = $this->find($workspace, $id);
        $this->keptByCampaign($workspace, $template, 'template');

        // Doc 21 Phase E1: a journey not archived keeps its e-mails' templates.
        if ($journey = $this->journeys->usingTemplate($workspace, $template->id)) {
            throw ValidationException::withMessages(['template' => "Journey {$journey} sends this template: it is kept while the journey is. Make it inactive instead."]);
        }

        // Phase C3a: a template a campaign sent e-mails with is kept, with them.
        if ($campaign = $this->messages->sentWith($workspace, $template)) {
            throw ValidationException::withMessages(['template' => "Campaign {$campaign} sent e-mails with this template: it is kept, with its history. Make it inactive instead."]);
        }

        DB::transaction(function () use ($template) {
            $this->templates->delete($template);

            ActivityLogService::record('deleted', "Deleted template {$template->name}", $template, ['source' => 'api']);
        });
    }

    /** A page of template $id's versions of $language, newest first. */
    public function versions(Workspace $workspace, int $id, string $language, int $page): LengthAwarePaginator
    {
        return $this->templates->versions($this->find($workspace, $id), $language, $page);
    }

    public function version(Workspace $workspace, int $id, int $versionId): MarketingTemplateVersion
    {
        return $this->templates->findVersion($this->find($workspace, $id), $versionId) ?? abort(404, 'Version not found.');
    }

    /**
     * Template $id's e-mail in $data's language - what is being written, if
     * given, else its latest version - for a contact of the business or sample
     * values: its subject, HTML and the variables left without a value.
     */
    public function preview(Workspace $workspace, int $id, array $data): array
    {
        $template = $this->find($workspace, $id);
        $language = $data['language'] ?? $template->default_language;
        $latest   = $template->latest->firstWhere('language', $language);

        if (! $latest && ! isset($data['content'])) {
            abort(404, "The template is not written in {$this->languageName($language)}.");
        }

        $written = isset($data['content']) ? $this->written($data) : ['subject' => $latest->subject, 'content' => $latest->content, 'fallbacks' => $latest->fallbacks];
        $contact = isset($data['contact_id']) ? ($this->contacts->findFor($workspace, (int) $data['contact_id']) ?? abort(404, 'Contact not found.')) : null;

        return [
            ...$this->renderer->email($workspace, $template, $language, $written['subject'], $written['content'], $written['fallbacks'] ?? [], $contact),
            'contact' => $contact?->name,
        ];
    }

    /** Phase C2a: refused while a campaign waiting to go out - awaiting approval or scheduled - takes $template; since C3a, one going out too. */
    private function keptByCampaign(Workspace $workspace, MarketingTemplate $template, string $key): void
    {
        $campaign = $this->campaigns->waitingWith($workspace, 'template_id', $template->id);

        if ($campaign !== null) {
            throw ValidationException::withMessages([$key => "Campaign {$campaign} is waiting to go out with this template: take it back to a draft, or cancel it, first."]);
        }

        $this->keptBySending($workspace, $template, $key);
    }

    /** Phase C3a: refused while a campaign going out - or paused - takes $template. */
    private function keptBySending(Workspace $workspace, MarketingTemplate $template, string $key): void
    {
        $campaign = $this->campaigns->sendingWith($workspace, 'template_id', $template->id);

        if ($campaign !== null) {
            throw ValidationException::withMessages([$key => "Campaign {$campaign} is going out with this template: let it finish, or stop it, first."]);
        }
    }

    /** The template's own fields, its name free in the business. */
    private function fields(Workspace $workspace, array $data, ?int $except = null): array
    {
        $name = trim($data['name']);

        if ($this->templates->nameTaken($workspace, $name, $except)) {
            throw ValidationException::withMessages(['name' => "A template named {$name} exists already."]);
        }

        return [
            'name'        => $name,
            'sender_name' => filled($data['sender_name'] ?? null) ? trim($data['sender_name']) : null,
            'reply_to'    => filled($data['reply_to'] ?? null) ? trim($data['reply_to']) : null,
        ];
    }

    /**
     * A language's subject, message and fallbacks as kept: the message cleaned,
     * every variable one there is (21.13: valid variables), a fallback kept
     * only for a variable used that can be missing.
     */
    private function written(array $data): array
    {
        $subject = trim(preg_replace('/\s+/', ' ', $data['subject']));
        $content = RichText::email($data['content']);

        if ($content === null) {
            throw ValidationException::withMessages(['content' => 'Write the message.']);
        }

        foreach (['subject' => $subject, 'content' => $content] as $key => $text) {
            if ($unknown = $this->renderer->unknown($text)) {
                throw ValidationException::withMessages([$key => '{{'.$unknown[0].'}} is not a variable: use one from the list.']);
            }
        }

        $used      = array_diff($this->renderer->used($subject, $content), MarketingEmailRenderer::ALWAYS);
        $fallbacks = collect($data['fallbacks'] ?? [])
            ->map(fn ($text) => is_string($text) ? trim($text) : null)
            ->filter(fn ($text, $key) => filled($text) && in_array($key, $used, true))
            ->sortKeys()
            ->all();

        return ['subject' => $subject, 'content' => $content, 'fallbacks' => $fallbacks === [] ? null : $fallbacks];
    }

    private function languageName(string $code): string
    {
        return $this->languages->findActiveByCode($code)?->name ?? strtoupper($code);
    }
}
