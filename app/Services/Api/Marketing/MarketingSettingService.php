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
 * the business's own where left empty, as its profile says it. Saving logs
 * what changed.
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
        $before = $this->settings->for($workspace)->only(self::SAVED);

        $settings = $this->settings->save($workspace, $fields);

        ActivityLogService::record('updated', 'Updated the Marketing, Loyalty and Engagement settings', $workspace, [
            'source' => 'api', 'changes' => SettingChanges::between($before, $settings->only(self::SAVED)),
        ]);

        return $this->show($workspace);
    }
}
