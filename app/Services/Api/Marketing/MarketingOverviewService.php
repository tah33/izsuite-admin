<?php

namespace App\Services\Api\Marketing;

use App\Models\User\Workspace;
use App\Repositories\User\MarketingConsentRepository;
use App\Services\Shared\BusinessCalendar;

/**
 * Marketing's Overview (Doc 21 section 21.4 - Phase A1): its marketing
 * contacts - the active contacts subscribed on at least one channel - and
 * how each channel stands, by 21.5's communication statuses: Subscribed,
 * Unsubscribed and Not Set. Its other figures come with the phases that
 * make them.
 */
class MarketingOverviewService
{
    public function __construct(
        protected MarketingConsentRepository $consents,
        protected BusinessCalendar $calendar,
    ) {}

    /** @return array{contacts: int, marketing_contacts: int, channels: list<array{channel: string, subscribed: int, unsubscribed: int, not_set: int}>} */
    public function show(Workspace $workspace): array
    {
        $statuses = $this->consents->channelStatuses($workspace, $this->calendar->today($workspace)->toDateString());

        return [
            'contacts'           => $statuses['contacts'],
            'marketing_contacts' => $statuses['reached'],
            'channels'           => collect($statuses['channels'])->map(fn (array $counts, string $channel) => [
                'channel'      => $channel,
                'subscribed'   => $counts['subscribed'],
                // Phase A2c: agreed to online, waiting to be confirmed.
                'pending'      => $counts['pending'],
                'unsubscribed' => $counts['unsubscribed'],
                'suppressed'   => $counts['suppressed'],
                'invalid'      => $counts['invalid'],
                'not_set'      => max(0, $statuses['contacts'] - array_sum($counts)),
            ])->values()->all(),
        ];
    }
}
