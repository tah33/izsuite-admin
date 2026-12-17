<?php

namespace App\Services\Api\Marketing;

use App\Models\User\MarketingSetting;
use App\Models\User\Workspace;
use App\Repositories\User\MarketingCampaignMessageRepository;
use App\Repositories\User\MarketingSettingRepository;
use App\Repositories\User\WorkspaceRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Support\Countries;
use App\Support\SettingChanges;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * Doc 21 Phase C4a: the sending controls (21.18). The business's own, in
 * Settings → Marketing - a daily limit, a campaign limit, a frequency cap,
 * quiet hours in its time zone (contacts have none of their own), the
 * countries campaigns are not sent to and how many more times an e-mail the
 * mail service refused is tried - with its plan's campaign e-mails a month,
 * set by izSuite's admins, and izSuite's pace. Sending and the pre-send
 * checks read them from here.
 */
class MarketingSendingControls
{
    /** How long a refused e-mail waits before its next try. */
    public const RETRY_MINUTES = 15;

    /** The most more tries a business may ask for. */
    public const MAX_RETRIES = 3;

    /** What a business saves here. */
    private const SAVED = ['daily_limit', 'campaign_limit', 'frequency_cap', 'frequency_days', 'quiet_from', 'quiet_until', 'excluded_countries', 'retries'];

    public function __construct(
        protected MarketingSettingRepository $settings,
        protected MarketingCampaignMessageRepository $messages,
        protected WorkspaceRepository $workspaces,
        protected BusinessCalendar $calendar,
    ) {}

    /**
     * The business's controls, as its Settings card shows them: with its
     * time zone, and its plan's campaign e-mails a month and those sent this
     * month.
     */
    public function show(Workspace $workspace): array
    {
        $controls = $this->for($workspace);

        return [...$controls, 'allowance' => ['limit' => $controls['allowance'], 'used' => $this->messages->sentSince($workspace, $this->monthStart($controls))]];
    }

    /** $data is validated (see SaveMarketingSendingRequest). */
    public function save(Workspace $workspace, array $data): array
    {
        $capped = filled($data['frequency_cap'] ?? null);
        $quiet  = filled($data['quiet_from'] ?? null);
        $fields = [
            'daily_limit'        => $data['daily_limit'] ?? null,
            'campaign_limit'     => $data['campaign_limit'] ?? null,
            'frequency_cap'      => $capped ? (int) $data['frequency_cap'] : null,
            'frequency_days'     => $capped ? (int) $data['frequency_days'] : null,
            'quiet_from'         => $quiet ? $data['quiet_from'] : null,
            'quiet_until'        => $quiet ? $data['quiet_until'] : null,
            'excluded_countries' => array_values(array_unique(array_map('strtoupper', $data['countries'] ?? []))) ?: null,
            'retries'            => (int) $data['retries'],
        ];

        $before = $this->logged($this->settings->for($workspace));

        $settings = $this->settings->save($workspace, $fields);

        ActivityLogService::record('updated', 'Updated the campaigns\' sending controls', $workspace, [
            'source' => 'api', 'changes' => SettingChanges::between($before, $this->logged($settings)),
        ]);

        return $this->show($workspace);
    }

    /**
     * $workspace's controls as sending reads them: no limit where null.
     *
     * @return array{daily_limit: ?int, campaign_limit: ?int, frequency_cap: ?int, frequency_days: ?int, quiet_from: ?string, quiet_until: ?string, countries: list<string>, retries: int, allowance: ?int, zone: string}
     */
    public function for(Workspace $workspace): array
    {
        $settings = $this->settings->for($workspace);

        return [
            'daily_limit'    => $settings->daily_limit,
            'campaign_limit' => $settings->campaign_limit,
            'frequency_cap'  => $settings->frequency_cap,
            'frequency_days' => $settings->frequency_cap ? $settings->frequency_days : null,
            'quiet_from'     => $settings->quiet_from,
            'quiet_until'    => $settings->quiet_from ? $settings->quiet_until : null,
            'countries'      => $settings->excluded_countries ?? [],
            'retries'        => $settings->retries ?? 2,
            // Phase D1: what is tracked (21.16), and the attribution period (21.17).
            'track_opens'      => (bool) ($settings->track_opens ?? true),
            'track_clicks'     => (bool) ($settings->track_clicks ?? true),
            'attribution_days' => (int) ($settings->attribution_days ?? 7),
            'allowance'      => $this->workspaces->termsOf($workspace)?->marketing_email_limit,
            'zone'           => $this->calendar->timezone($workspace),
        ];
    }

    /** When the quiet hours that $at falls in end - null when it falls in none. */
    public function quietEnd(array $controls, CarbonInterface $at): ?CarbonImmutable
    {
        if ($controls['quiet_from'] === null || $controls['quiet_until'] === null) {
            return null;
        }

        $local = CarbonImmutable::instance($at)->setTimezone($controls['zone']);
        $time  = $local->format('H:i');
        [$from, $until] = [$controls['quiet_from'], $controls['quiet_until']];

        // 21:00 to 08:00 crosses midnight: quiet from 21:00, and until 08:00.
        $quiet = $from < $until ? ($time >= $from && $time < $until) : ($time >= $from || $time < $until);

        if (! $quiet) {
            return null;
        }

        $end = $local->setTimeFromTimeString($until);

        return ($end->lessThanOrEqualTo($local) ? $end->addDay() : $end)->utc();
    }

    /**
     * How many campaign e-mails may still go today and this month - null
     * where there is no limit.
     *
     * @return array{day: ?int, month: ?int}
     */
    public function room(Workspace $workspace, array $controls): array
    {
        return [
            'day'   => $controls['daily_limit'] === null ? null : max(0, $controls['daily_limit'] - $this->messages->sentSince($workspace, $this->dayStart($controls))),
            'month' => $controls['allowance'] === null ? null : max(0, $controls['allowance'] - $this->messages->sentSince($workspace, $this->monthStart($controls))),
        ];
    }

    /** The start of tomorrow in the business's time zone: when a campaign past its daily limit goes on. */
    public function tomorrow(array $controls): CarbonImmutable
    {
        return $this->dayStart($controls)->addDay();
    }

    /** Whether $address already had the frequency cap's campaign e-mails within its days. */
    public function capped(Workspace $workspace, array $controls, string $address): bool
    {
        return $controls['frequency_cap'] !== null && $this->messages->sentTo($workspace, $address, $this->capStart($controls)) >= $controls['frequency_cap'];
    }

    /** The frequency cap in words: "3 campaign e-mails in 7 days". */
    public function capText(array $controls): string
    {
        [$cap, $days] = [(int) $controls['frequency_cap'], (int) $controls['frequency_days']];

        return number_format($cap).' '.Str::plural('campaign e-mail', $cap)." in {$days} ".Str::plural('day', $days);
    }

    /** Since when the frequency cap counts. */
    public function capStart(array $controls): CarbonImmutable
    {
        return now()->toImmutable()->subDays((int) $controls['frequency_days']);
    }

    /** When an e-mail refused on its $attempts-th try is tried again - null when it is not, and Fails. */
    public function retryAt(array $controls, int $attempts): ?CarbonImmutable
    {
        return $attempts <= $controls['retries'] ? now()->toImmutable()->addMinutes(self::RETRY_MINUTES) : null;
    }

    /** izSuite's pace: how many seconds the next batch waits, $sent having just gone. */
    public function pace(int $sent): int
    {
        return $sent > 0 ? (int) ceil($sent * 60 / max(1, (int) config('marketing.per_minute', 300))) : 0;
    }

    /** "21:00 to 08:00" - null without quiet hours. */
    public function quietHours(array $controls): ?string
    {
        return $controls['quiet_from'] && $controls['quiet_until'] ? "{$controls['quiet_from']} to {$controls['quiet_until']}" : null;
    }

    /** $codes by name: "Germany and France". */
    public function countryNames(array $codes): string
    {
        return collect($codes)->map(fn (string $code) => Countries::name($code) ?? $code)->join(', ', ' and ');
    }

    /**
     * The start of today in the business's time zone, in UTC: a query or a
     * column takes a time as it is written, whatever its zone.
     */
    private function dayStart(array $controls): CarbonImmutable
    {
        return now($controls['zone'])->toImmutable()->startOfDay()->utc();
    }

    /** The start of this month in the business's time zone, in UTC: its plan's campaign e-mails are counted over it. */
    private function monthStart(array $controls): CarbonImmutable
    {
        return now($controls['zone'])->toImmutable()->startOfMonth()->utc();
    }

    /** What the Activity Log compares of $settings. */
    private function logged(MarketingSetting $settings): array
    {
        return [...$settings->only(self::SAVED), 'excluded_countries' => implode(', ', $settings->excluded_countries ?? []), 'retries' => $settings->retries ?? 2];
    }
}
