<?php

namespace App\Services\Reports\Marketing;

use App\Models\User\MarketingConsent;
use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;

/**
 * Marketing Contact Status (Doc 21 section 21.35 - Phase J2): how the
 * business's active contacts stand on each channel today (21.5) - subscribed,
 * waiting to confirm it, unsubscribed, suppressed, invalid or not set - as
 * Marketing's Overview counts them.
 */
class ContactStatusReport extends MarketingReport
{
    /** Each status, as the app names it. */
    private const STATUSES = ['subscribed' => 'Subscribed', 'pending' => 'Pending Confirmation', 'unsubscribed' => 'Unsubscribed', 'suppressed' => 'Suppressed', 'invalid' => 'Invalid', 'not_set' => 'Not Set'];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $today    = $this->calendar->today($workspace)->toDateString();
        $statuses = $this->contacts->statuses($workspace, $today);
        $contacts = $statuses['contacts'];
        $rows     = [];

        foreach ($statuses['channels'] as $channel => $counts) {
            $rows[] = [
                'group' => MarketingConsent::CHANNEL_NAMES[$channel], ...$counts, 'not_set' => $contacts - array_sum($counts), 'share' => $this->share($counts['subscribed'], $contacts),
            ];
        }

        return new ReportTable(
            title: $filters['report_name'] ?? 'Marketing Contact Status',
            period: 'As they stand on '.$this->day($today, $filters),
            columns: [
                $this->column('group', 'Channel'),
                ...array_map(fn (string $status, string $label) => $this->column($status, $label, 'number'), array_keys(self::STATUSES), self::STATUSES),
                $this->column('share', 'Subscribed Share', 'percent'),
            ],
            rows: $rows,
            summary: [
                ['label' => 'Active Contacts', 'value' => (string) $contacts, 'currency' => null, 'type' => 'number'],
                ['label' => 'Marketing Contacts', 'value' => (string) $statuses['reached'], 'currency' => null, 'type' => 'number'],
                ['label' => 'Their Share', 'value' => $this->share($statuses['reached'], $contacts) ?? '0.0', 'currency' => null, 'type' => 'percent'],
            ],
            notes: [
                'Every active contact, once on each channel, so the channels are not added up. Marketing Contacts are those subscribed on one channel at least, and not blocked there.',
                'Subscribed: agreed to one purpose at least. Pending Confirmation: asked by e-mail to confirm it. Unsubscribed: said no, or took it back. Suppressed: on the suppression list for a complaint, or as blocked or legally restricted. Invalid: a hard bounce or an invalid address. Not Set: nothing recorded, or only consents that have expired.',
            ],
        );
    }
}
