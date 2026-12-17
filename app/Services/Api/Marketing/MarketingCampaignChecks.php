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
 * takes each recipient's language and version from here. Phase C4a adds the
 * sending controls (21.18): the countries left out, the campaign limit, the
 * frequency cap, the daily limit, the plan's monthly allowance and the quiet
 * hours.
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
        protected MarketingSendingControls $controls,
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
        $controls = $this->controls->for($workspace);
        $reach    = null;
        $capped   = 0;
        $sample   = [];
        $skipped  = [];

        if ($campaign->audience && $campaign->purpose?->is_active) {
            $among  = $this->audiences->memberIds($workspace, $campaign->audience, $today);
            $reach  = $this->messages->reach($workspace, $among, $campaign->purpose->id, $today, $controls['countries']);
            $capped = $controls['frequency_cap'] === null ? 0 : $this->messages->capped($workspace, $among, $campaign->purpose->id, $today, $controls['countries'], $controls['frequency_cap'], $this->controls->capStart($controls));

            if ($versions->isNotEmpty()) {
                $default = $this->defaultLanguage($workspace);

                foreach ($this->messages->recipientContacts($workspace, $among, $campaign->purpose->id, $today, countries: $controls['countries'])->cursor() as $contact) {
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
            ...$this->audience($campaign, $reach, $controls),
            $this->check('unsubscribe', 'Unsubscribe', self::OK, 'Each e-mail carries a link to unsubscribe, which mail programs offer in one click too.'),
            $this->template($template, $versions),
            $reach && $versions->isNotEmpty() ? $this->variables($skipped) : null,
            $this->frequency($reach, $controls, $capped),
            ...$this->limits($workspace, $reach, $controls),
            $this->check('cost', 'Third-Party Cost', self::OK, 'None: e-mail goes through izSuite\'s own mail service.'),
            $this->timing($campaign, $controls),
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

    /** Its audience, who in it agreed, those left out, and its recipients - no more than a campaign may reach. */
    private function audience(MarketingCampaign $campaign, ?array $reach, array $controls): array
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

        $shared = $reach['agreed'] - $reach['blocked'] - $reach['no_address'] - $reach['excluded'] - $reach['recipients'];
        $limit  = $controls['campaign_limit'];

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
            // Phase C4a: the countries campaigns are not sent to, where the business has some.
            $controls['countries'] === [] ? null : $this->check('countries', 'Countries', self::OK, $reach['excluded']
                ? $this->count($reach['excluded'], 'of them is', 'of them are').' in the countries campaigns are not sent to: left out.'
                : 'None of them is in the countries campaigns are not sent to.'),
            match (true) {
                $reach['recipients'] === 0 => $this->check('recipients', 'Recipients', self::PROBLEM, 'Nobody to send it to.'),
                $limit !== null && $reach['recipients'] > $limit => $this->check('recipients', 'Recipients', self::PROBLEM, 'About '.$this->count($reach['recipients'], 'recipient').': more than the '.number_format($limit).' a campaign may reach. Narrow its audience, or raise the limit in Settings.'),
                default => $this->check('recipients', 'Recipients', self::OK, 'About '.$this->count($reach['recipients'], 'recipient').'.'),
            },
        ];
    }

    /** Phase C4a: the recipients the frequency cap holds back - $capped of them. */
    private function frequency(?array $reach, array $controls, int $capped): array
    {
        if ($controls['frequency_cap'] === null) {
            return $this->check('frequency', 'Frequency Cap', self::OK, 'None set: an address may get any number of campaign e-mails.');
        }

        $cap = $this->controls->capText($controls);

        return match (true) {
            $reach === null => $this->check('frequency', 'Frequency Cap', self::OK, "At most {$cap} to an address."),
            $capped > 0     => $this->check('frequency', 'Frequency Cap', self::WARNING, $this->count($capped, 'of them has', 'of them have')." already had {$cap}, the frequency cap: they are skipped."),
            default         => $this->check('frequency', 'Frequency Cap', self::OK, "None of them has had {$cap}, the frequency cap."),
        };
    }

    /** Phase C4a: the business's daily limit and its plan's campaign e-mails a month, against its recipients. */
    private function limits(Workspace $workspace, ?array $reach, array $controls): array
    {
        $room       = $this->controls->room($workspace, $controls);
        $recipients = $reach['recipients'] ?? 0;
        $day        = $controls['daily_limit'];
        $month      = $controls['allowance'];

        return [
            match (true) {
                $day === null => $this->check('daily', 'Daily Limit', self::OK, 'None set: its e-mails go out as fast as izSuite sends them.'),
                $recipients > $room['day'] => $this->check('daily', 'Daily Limit', self::WARNING, 'About '.$this->count($recipients, 'recipient').', with '.number_format($room['day']).' of today\'s '.number_format($day).' e-mails left: the rest go out on the days after, '.number_format($day).' a day.'),
                default => $this->check('daily', 'Daily Limit', self::OK, number_format($room['day']).' of today\'s '.number_format($day).' e-mails left.'),
            },
            match (true) {
                $month === null => $this->check('allowance', 'Monthly Allowance', self::OK, 'Your plan has no monthly limit on campaign e-mails.'),
                $room['month'] === 0 => $this->check('allowance', 'Monthly Allowance', self::PROBLEM, 'This month\'s '.number_format($month).' campaign e-mails on your plan are used up: it can go out next month, or on a plan with more.'),
                $recipients > $room['month'] => $this->check('allowance', 'Monthly Allowance', self::WARNING, 'About '.$this->count($recipients, 'recipient').', with '.number_format($room['month']).' of your plan\'s '.number_format($month).' campaign e-mails left this month: it pauses once they are used up.'),
                default => $this->check('allowance', 'Monthly Allowance', self::OK, number_format($room['month']).' of your plan\'s '.number_format($month).' campaign e-mails left this month.'),
            },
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

    /** Its time, in the business's time zone - and, since Phase C4a, whether it falls in the quiet hours. */
    private function timing(MarketingCampaign $campaign, array $controls): array
    {
        $zone  = $controls['zone'];
        $at    = fn ($moment, string $format = 'j M Y, H:i') => CarbonImmutable::instance($moment)->setTimezone($zone)->format($format);
        $quiet = $this->controls->quietHours($controls);
        $end   = $campaign->started_at === null ? $this->controls->quietEnd($controls, $campaign->scheduled_for ?? now()) : null;
        $note  = $quiet ? " No campaign e-mails go out in the quiet hours, {$quiet}." : '';

        if ($end !== null) {
            return $this->check('timing', 'Timing', self::WARNING, $campaign->scheduled_for !== null
                ? "Goes out on {$at($campaign->scheduled_for)}, {$zone} - in the quiet hours, {$quiet}: it starts at {$at($end, 'H:i')}."
                : "It is the quiet hours, {$quiet}, in {$zone}: sent now, it starts going out at {$at($end, 'H:i')}.");
        }

        return $this->check('timing', 'Timing', self::OK, match (true) {
            $campaign->started_at !== null    => "Started going out on {$at($campaign->started_at)}, {$zone}.",
            $campaign->scheduled_for !== null => "Goes out on {$at($campaign->scheduled_for)}, {$zone}.{$note}",
            default                           => "Goes out now, or at the time it is scheduled for, in {$zone}.{$note}",
        });
    }

    private function check(string $key, string $label, string $status, string $message): array
    {
        return ['key' => $key, 'status' => $status, 'label' => $label, 'message' => $message];
    }

    /** "1 recipient", "3 recipients" - or with $plural for the many. */
    private function count(int $count, string $one, ?string $plural = null): string
    {
        return number_format($count).' '.($count === 1 ? $one : ($plural ?? Str::plural($one)));
    }
}
