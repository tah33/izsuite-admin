<?php

namespace App\Services\Api\Marketing;

use App\Models\User\Contact;
use App\Models\User\MarketingConsent;
use App\Models\User\MarketingSuppression;
use App\Models\User\Workspace;
use App\Repositories\User\MarketingSuppressionRepository;
use Illuminate\Support\Collection;

/**
 * A contact's communication status on each channel (Doc 21 section 21.5 -
 * Phase A2a): the suppression list first - Invalid, then Suppressed, then
 * Unsubscribed - then the answers standing for its purposes: Subscribed
 * with a consent given for one of them, not expired; Pending Confirmation
 * with one agreed to online waiting to be confirmed (Phase A2c) and none
 * given; Unsubscribed with one refused or withdrawn, and none given or
 * waiting; else Not Set. As the Overview counts
 * them (MarketingConsentRepository::channelStatuses()).
 */
class MarketingContactStatus
{
    /** The suppression list's statuses, the strongest first. */
    private const ORDER = ['invalid', 'suppressed', 'unsubscribed'];

    public function __construct(protected MarketingSuppressionRepository $suppressions) {}

    /**
     * $contact's status on each channel, with the entry on the suppression
     * list behind it, if one is; $consents are theirs, marked - each with its
     * shown_status and whether it is the one standing.
     *
     * @return list<array{channel: string, status: string, suppression: ?MarketingSuppression}>
     */
    public function of(Workspace $workspace, Contact $contact, Collection $consents): array
    {
        $entries = $this->suppressions->standingFor($workspace, $contact);

        return collect(MarketingConsent::CHANNELS)->map(function (string $channel) use ($consents, $entries) {
            $entry    = $entries->where('channel', $channel)->sortBy(fn (MarketingSuppression $suppression) => array_search($suppression->status(), self::ORDER, true))->first();
            $standing = $consents->where('channel', $channel)->where('standing', true);

            return [
                'channel'     => $channel,
                'status'      => $entry?->status() ?? match (true) {
                    $standing->contains('shown_status', MarketingConsent::GIVEN)                                                                        => 'subscribed',
                    // Phase A2c: agreed to online, waiting to be confirmed.
                    $standing->contains('shown_status', MarketingConsent::PENDING)                                                                      => 'pending',
                    $standing->contains(fn (MarketingConsent $consent) => in_array($consent->shown_status, [MarketingConsent::REFUSED, MarketingConsent::WITHDRAWN], true)) => 'unsubscribed',
                    default                                                                                                                              => 'not_set',
                },
                'suppression' => $entry,
            ];
        })->all();
    }
}
