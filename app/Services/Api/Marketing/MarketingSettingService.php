<?php

namespace App\Services\Api\Marketing;

use App\Models\User\MarketingSetting;
use App\Models\User\Workspace;
use App\Repositories\User\BusinessSettingRepository;
use App\Repositories\User\MarketingSettingRepository;
use App\Services\Shared\ActivityLogService;
use App\Support\SettingChanges;
use Illuminate\Support\Arr;

/**
 * Settings → Marketing, Loyalty and Engagement (Doc 21 section 21.31 -
 * Phase A1): who marketing messages come from - the sender's name and the
 * reply-to address - and the language they are written in by default, each
 * the business's own where left empty, as its profile says it - and, from
 * Phase A2c, the Marketing Contact rules: whether consent given online
 * waits for the customer to confirm it by e-mail; from Phase C2a, whether
 * campaigns wait for someone who may approve them. Saving logs what changed.
 */
class MarketingSettingService
{
    /** What a business saves here. */
    private const SAVED = ['sender_name', 'reply_to', 'default_language'];

    public function __construct(
        protected MarketingSettingRepository $settings,
        protected BusinessSettingRepository $profiles,
    ) {}

    /** @return array{settings: MarketingSetting, defaults: array{sender_name: ?string, reply_to: ?string, default_language: ?string}} */
    public function show(Workspace $workspace): array
    {
        $profile = $this->profiles->findFor($workspace);

        return [
            'settings' => $this->settings->for($workspace),
            'defaults' => [
                'sender_name'      => $profile?->trading_name ?: ($profile?->business_name ?: $workspace->name),
                'reply_to'         => $profile?->email,
                'default_language' => $profile?->language,
            ],
        ];
    }

    /** $data is validated (see SaveMarketingSettingsRequest); an empty field leaves the business's own. */
    public function save(Workspace $workspace, array $data): array
    {
        $fields = array_map(fn ($value) => is_string($value) && trim($value) !== '' ? trim($value) : null, Arr::only($data, self::SAVED));

        // Phase A2c: the Marketing Contact rules - confirmed opt-in - kept as they are when not sent.
        if (array_key_exists('confirm_opt_in', $data)) {
            $fields['confirm_opt_in'] = (bool) $data['confirm_opt_in'];
        }

        // Phase C2a: whether campaigns wait for approval - kept as it is when not sent.
        if (array_key_exists('campaign_approval', $data)) {
            $fields['campaign_approval'] = (bool) $data['campaign_approval'];
        }

        // Phase D1: what is tracked (21.16), and the attribution period (21.17) - each kept as it is when not sent.
        foreach (['track_opens', 'track_clicks'] as $tracked) {
            if (array_key_exists($tracked, $data)) {
                $fields[$tracked] = (bool) $data[$tracked];
            }
        }

        if (array_key_exists('attribution_days', $data)) {
            $fields['attribution_days'] = (int) $data['attribution_days'];
        }

        $before = $this->logged($this->settings->for($workspace));

        $settings = $this->settings->save($workspace, $fields);

        ActivityLogService::record('updated', 'Updated the Marketing, Loyalty and Engagement settings', $workspace, [
            'source' => 'api', 'changes' => SettingChanges::between($before, $this->logged($settings)),
        ]);

        return $this->show($workspace);
    }

    /**
     * Phase A2c: who $workspace's marketing comes from - its sender's name
     * and reply-to address, the business's own where left empty - for the
     * e-mails Marketing sends.
     *
     * @return array{name: string, reply_to: ?string}
     */
    public function senderOf(Workspace $workspace): array
    {
        ['settings' => $settings, 'defaults' => $defaults] = $this->show($workspace);

        return ['name' => $settings->sender_name ?: (string) $defaults['sender_name'], 'reply_to' => $settings->reply_to ?: $defaults['reply_to']];
    }

    /** What the Activity Log compares of $settings: the fields saved, the rules - off until first turned on - and the tracking. */
    private function logged(MarketingSetting $settings): array
    {
        return [
            ...$settings->only(self::SAVED),
            'confirm_opt_in'    => (bool) $settings->confirm_opt_in,
            'campaign_approval' => (bool) $settings->campaign_approval,
            'track_opens'       => (bool) ($settings->track_opens ?? true),
            'track_clicks'      => (bool) ($settings->track_clicks ?? true),
            'attribution_days'  => (int) ($settings->attribution_days ?? 7),
        ];
    }
}
