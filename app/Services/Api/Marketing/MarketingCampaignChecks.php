<?php

namespace App\Services\Api\Marketing;

use App\Models\User\MarketingCampaign;
use App\Models\User\MarketingTemplate;
use App\Models\User\MarketingTemplateVersion;
use App\Models\User\Workspace;
use App\Repositories\Admin\LanguageRepository;
use App\Repositories\User\AudienceRepository;
use App\Repositories\User\MarketingCampaignMessageRepository;
use App\Repositories\User\MarketingTemplateRepository;
use App\Services\Shared\BusinessCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Doc 21 Phase C3a: a campaign's pre-send checks (21.13) - the mail
 * service, its sender, its audience and who in it agreed to its consent
 * purpose by e-mail, those the suppression list or a missing address leaves
 * out, its unsubscribe link, its template, the variables its recipients
 * lack, its recipients, its cost and its time - each OK, a warning, or a
 * problem, which stops it going out; with a few of its recipients. Sending
 * takes each recipient's language and version from here.
 */
class MarketingCampaignChecks
{
    public const OK = 'ok';

    public const WARNING = 'warning';

    public const PROBLEM = 'problem';

    /** How many recipients the checks show. */
    public const SAMPLE = 5;

    public function __construct(
        protected MarketingCampaignMessageRepository $messages,
        protected AudienceRepository $audiences,
        protected MarketingTemplateRepository $templates,
        protected MarketingSettingService $marketing,
        protected MarketingEmailRenderer $renderer,
        protected LanguageRepository $languages,
        protected BusinessCalendar $calendar,
    ) {}

    /**
     * $campaign's checks, as they stand.
     *
     * @return array{ready: bool, recipients: int, checks: list<array{key: string, status: string, label: string, message: string}>, sample: list<array{name: string, address: string, language: ?string}>, languages: list<array{code: string, name: string}>}
     */
    public function run(Workspace $workspace, MarketingCampaign $campaign): array
    {
        $today    = $this->calendar->today($workspace)->toDateString();
        $template = $campaign->template;
        $versions = $template ? $this->versions($template) : collect();
        $sender   = $template ? $this->renderer->senderOf($workspace, $template) : $this->marketing->senderOf($workspace);
        $reach    = null;
        $sample   = [];
        $skipped  = [];

        if ($campaign->audience && $campaign->purpose?->is_active) {
            $among = $this->audiences->memberIds($workspace, $campaign->audience, $today);
            $reach = $this->messages->reach($workspace, $among, $campaign->purpose->id, $today);

            if ($versions->isNotEmpty()) {
                $default = $this->defaultLanguage($workspace);

                foreach ($this->messages->recipientContacts($workspace, $among, $campaign->purpose->id, $today)->cursor() as $contact) {
                    $version = $this->versionFor($versions, $contact->preferred_language, $default, $template->default_language);

                    foreach ($this->missing($version, $this->renderer->values($contact, $sender['name'])) as $variable) {
                        $skipped[$variable] = ($skipped[$variable] ?? 0) + 1;
                    }

                    if (count($sample) < self::SAMPLE) {
                        $sample[] = ['name' => (string) $contact->name, 'address' => $contact->recipient_address, 'language' => $version->language];
                    }
                }
            }
        }

        $checks = array_values(array_filter([
            $this->mail(),
            $this->check('sender', 'Sender', self::OK, "From {$sender['name']}, at izSuite's address ".config('mail.from.address').($sender['reply_to'] ? "; replies go to {$sender['reply_to']}." : '.')),
            ...$this->audience($campaign, $reach),
            $this->check('unsubscribe', 'Unsubscribe', self::OK, 'Each e-mail carries a link to unsubscribe, which mail programs offer in one click too.'),
            $this->template($template, $versions),
            $reach && $versions->isNotEmpty() ? $this->variables($skipped) : null,
            $this->check('cost', 'Third-Party Cost', self::OK, 'None: e-mail goes through izSuite\'s own mail service.'),
            $this->timing($workspace, $campaign),
        ]));

        return [
            'ready'      => ! collect($checks)->contains('status', self::PROBLEM),
            'recipients' => $reach['recipients'] ?? 0,
            'checks'     => $checks,
            'sample'     => $sample,
            // Phase C3b: the template's languages, for a test in each.
            'languages'  => $this->languageNames($versions),
        ];
    }

    /** What stops $campaign going out, by field: none when it may. */
    public function problems(Workspace $workspace, MarketingCampaign $campaign): array
    {
        return collect($this->run($workspace, $campaign)['checks'])->where('status', self::PROBLEM)->mapWithKeys(fn (array $check) => [$check['key'] => $check['message']])->all();
    }

    /** $template's latest version of each language, by language. */
    public function versions(MarketingTemplate $template): Collection
    {
        return $this->templates->latestVersions($template)->keyBy('language');
    }

    /** What a message is written in when a contact has none of their own: Marketing's language, else the business's. */
    public function defaultLanguage(Workspace $workspace): ?string
    {
        ['settings' => $settings, 'defaults' => $defaults] = $this->marketing->show($workspace);

        return $settings->default_language ?: $defaults['default_language'];
    }

    /** The version a contact gets: in their preferred language where the template has it, else Marketing's, else the template's first. */
    public function versionFor(Collection $versions, ?string $preferred, ?string $default, string $first): MarketingTemplateVersion
    {
        foreach ([$preferred, $default, $first] as $language) {
            if ($language !== null && $versions->has($language)) {
                return $versions[$language];
            }
        }

        return $versions->first();
    }

    /** The variables $version uses that $values lack, with no fallback: its e-mail is not sent without them. */
    public function missing(MarketingTemplateVersion $version, array $values): array
    {
        $fallbacks = $version->fallbacks ?? [];

        return array_values(array_filter(
            $this->renderer->used($version->subject, (string) $version->content),
            fn (string $variable) => array_key_exists($variable, MarketingEmailRenderer::VARIABLES)
                && ! in_array($variable, MarketingEmailRenderer::ALWAYS, true)
                && ($values[$variable] ?? null) === null
                && blank($fallbacks[$variable] ?? null),
        ));
    }

    private function mail(): array
    {
        return in_array(config('mail.default'), ['log', 'array'], true)
            ? $this->check('mail', 'Mail Service', self::WARNING, 'izSuite has no mail service set up: e-mails are only logged, not delivered.')
            : $this->check('mail', 'Mail Service', self::OK, 'Sent through izSuite\'s mail service.');
    }

    /** Its audience, who in it agreed, those left out, and its recipients. */
    private function audience(MarketingCampaign $campaign, ?array $reach): array
    {
        if ($campaign->audience === null) {
            return [$this->check('audience', 'Audience', self::PROBLEM, 'Choose its audience.')];
        }

        $members = $reach ? ': '.$this->count($reach['members'], 'active contact') : '';
        $checks  = [$this->check('audience', 'Audience', self::OK, "{$campaign->audience->name}{$members}.")];

        if ($campaign->purpose === null) {
            return [...$checks, $this->check('consent', 'Consent', self::PROBLEM, 'Choose its consent purpose.')];
        }

        if (! $campaign->purpose->is_active) {
            return [...$checks, $this->check('consent', 'Consent', self::PROBLEM, "Its consent purpose, {$campaign->purpose->name}, is switched off: choose another.")];
        }

        $shared = $reach['agreed'] - $reach['blocked'] - $reach['no_address'] - $reach['recipients'];

        return [
            ...$checks,
            $this->check('consent', 'Consent', $reach['agreed'] ? self::OK : self::PROBLEM, $reach['agreed']
                ? "{$reach['agreed']} of them agreed to {$campaign->purpose->name} by e-mail."
                : "None of them agreed to {$campaign->purpose->name} by e-mail."),
            $this->check('suppression', 'Suppression', self::OK, $reach['blocked']
                ? $this->count($reach['blocked'], 'of them is', 'of them are').' on the suppression list or unsubscribed: left out.'
                : 'None of them is on the suppression list.'),
            $this->check('addresses', 'Addresses', $reach['no_address'] ? self::WARNING : self::OK, trim(
                ($reach['no_address'] ? $this->count($reach['no_address'], 'has', 'have').' no e-mail address: left out. ' : 'Each has an e-mail address. ')
                .($shared > 0 ? $this->count($shared, 'shares an address', 'share an address').' with another contact: each address gets one e-mail.' : ''),
            )),
            $this->check('recipients', 'Recipients', $reach['recipients'] ? self::OK : self::PROBLEM, $reach['recipients']
                ? 'About '.$this->count($reach['recipients'], 'recipient').'.'
                : 'Nobody to send it to.'),
        ];
    }

    private function template(?MarketingTemplate $template, Collection $versions): array
    {
        if ($template === null) {
            return $this->check('template', 'Template', self::PROBLEM, 'Choose its template.');
        }

        if ($template->status !== MarketingTemplate::ACTIVE) {
            $is = $template->status === MarketingTemplate::DRAFT ? 'a draft' : 'inactive';

            return $this->check('template', 'Template', self::PROBLEM, "Its template, {$template->name}, is {$is}: make it active first.");
        }

        $in = collect($this->languageNames($versions))->pluck('name')->join(', ', ' and ');

        return $this->check('template', 'Template', self::OK, "{$template->name}, active, in {$in}.");
    }

    /** $versions' languages with their names, in $versions' order. @return list<array{code: string, name: string}> */
    private function languageNames(Collection $versions): array
    {
        $names = $this->languages->getActive()->pluck('name', 'code');

        return $versions->keys()->map(fn (string $code) => ['code' => $code, 'name' => $names[$code] ?? strtoupper($code)])->values()->all();
    }

    /** @param array<string, int> $skipped how many recipients lack each variable */
    private function variables(array $skipped): array
    {
        if ($skipped === []) {
            return $this->check('variables', 'Variables', self::OK, 'Each recipient has what their e-mail uses, or its fallback.');
        }

        $lacking = collect($skipped)->map(fn (int $count, string $variable) => $this->count($count, 'has', 'have').' no '.MarketingEmailRenderer::VARIABLES[$variable])->join(', ', ' and ');

        return $this->check('variables', 'Variables', self::WARNING, "{$lacking}, which their e-mail uses without a fallback: they are skipped.");
    }

    private function timing(Workspace $workspace, MarketingCampaign $campaign): array
    {
        $zone = $this->calendar->timezone($workspace);
        $at   = fn ($moment) => CarbonImmutable::instance($moment)->setTimezone($zone)->format('j M Y, H:i');

        return $this->check('timing', 'Timing', self::OK, match (true) {
            $campaign->started_at !== null    => "Started going out on {$at($campaign->started_at)}, {$zone}.",
            $campaign->scheduled_for !== null => "Goes out on {$at($campaign->scheduled_for)}, {$zone}.",
            default                           => "Goes out now, or at the time it is scheduled for, in {$zone}.",
        });
    }

    private function check(string $key, string $label, string $status, string $message): array
    {
        return ['key' => $key, 'status' => $status, 'label' => $label, 'message' => $message];
    }

    /** "1 recipient", "3 recipients" - or with $plural for the many. */
    private function count(int $count, string $one, ?string $plural = null): string
    {
        return $count.' '.($count === 1 ? $one : ($plural ?? Str::plural($one)));
    }
}
