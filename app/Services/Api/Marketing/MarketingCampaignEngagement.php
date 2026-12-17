<?php

namespace App\Services\Api\Marketing;

use App\Models\User\MarketingEngagement;
use App\Models\User\Workspace;
use App\Repositories\User\MarketingCampaignMessageRepository;
use App\Repositories\User\MarketingCampaignRepository;
use App\Repositories\User\MarketingEngagementRepository;
use App\Repositories\User\MarketingSettingRepository;

/**
 * Doc 21 Phase D1: what a campaign's recipients did with its e-mails (21.16)
 * - of the e-mails sent (taken by the mail service: whether each was
 * delivered waits for the providers' reports), how many were opened - an
 * estimate - had a link clicked, went on to the business's storefront
 * through one (Phase D2a) or led to an unsubscribe, each as a share
 * of those sent, and its links by how many clicked them. Never a financial
 * total.
 */
class MarketingCampaignEngagement
{
    public function __construct(
        protected MarketingCampaignRepository $campaigns,
        protected MarketingCampaignMessageRepository $messages,
        protected MarketingEngagementRepository $engagements,
        protected MarketingSettingRepository $settings,
    ) {}

    /**
     * Campaign $id's engagement.
     *
     * @return array{sent: int, opens: array, clicks: array, visits: array, unsubscribes: array, links: \Illuminate\Support\Collection, tracking: array{opens: bool, clicks: bool}}
     */
    public function show(Workspace $workspace, int $id): array
    {
        $campaign = $this->campaigns->findFor($workspace, $id) ?? abort(404, 'Campaign not found.');
        $sent     = $this->messages->sentCount($campaign);
        $figures  = $this->engagements->figures($campaign);
        $settings = $this->settings->for($workspace);

        return [
            'sent'         => $sent,
            'opens'        => $this->figure($figures[MarketingEngagement::OPEN], $sent),
            'clicks'       => $this->figure($figures[MarketingEngagement::CLICK], $sent),
            // Phase D2a: clicks on to the business's own storefront.
            'visits'       => $this->figure($figures[MarketingEngagement::VISIT], $sent),
            'unsubscribes' => $this->figure($figures[MarketingEngagement::UNSUBSCRIBE], $sent),
            'links'        => $this->engagements->links($campaign),
            'tracking'     => ['opens' => (bool) ($settings->track_opens ?? true), 'clicks' => (bool) ($settings->track_clicks ?? true)],
        ];
    }

    /** $figure with its rate: the share of the $sent e-mails that had one, in per cent to one place - null before any went. */
    private function figure(array $figure, int $sent): array
    {
        return [...$figure, 'rate' => $sent > 0 ? round($figure['unique'] * 100 / $sent, 1) : null];
    }
}
