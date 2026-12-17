<?php

namespace App\Services\Api\Marketing;

use App\Models\User\MarketingCampaignMessage;
use App\Models\User\MarketingEngagement;
use App\Repositories\User\MarketingEngagementRepository;

/**
 * Doc 21 Phase D1: a campaign e-mail's open image and links (21.16), at the
 * API's own address. Each load of the image counts as an open - an estimate:
 * mail programs block images, or load them all on arrival - and each link
 * followed as a click, the reader sent on to the link the e-mail carried and
 * only to that. Each is recorded only while Settings track it, and nothing
 * once its address is on the suppression list - unsubscribed, say: tracking
 * respects consent - though its links still work. Nothing here touches a
 * financial total.
 */
class MarketingEngagementTracking
{
    public function __construct(protected MarketingEngagementRepository $engagements) {}

    /** Records $token's e-mail opened; nothing for a token never made. */
    public function opened(string $token): void
    {
        $message = $this->engagements->messageByToken($token);

        if ($message && $this->tracking($message)['opens']) {
            $this->engagements->record($message, MarketingEngagement::OPEN);
        }
    }

    /** Where link $n of $token's e-mail goes - its click recorded - or null for no such link. */
    public function clicked(string $token, int $n): ?string
    {
        $message = $this->engagements->messageByToken($token);
        $url     = $message?->links[$n] ?? null;

        if (! is_string($url) || $url === '') {
            return null;
        }

        $tracking = $this->tracking($message);

        // Followed with its images blocked, it was opened all the same.
        if ($tracking['opens'] && ! $this->engagements->has($message, MarketingEngagement::OPEN)) {
            $this->engagements->record($message, MarketingEngagement::OPEN);
        }

        if ($tracking['clicks']) {
            $this->engagements->record($message, MarketingEngagement::CLICK, $url);
        }

        return $url;
    }

    /**
     * What of $message's reader is still recorded: what Settings track -
     * nothing once their address is on the suppression list.
     *
     * @return array{opens: bool, clicks: bool}
     */
    private function tracking(MarketingCampaignMessage $message): array
    {
        return $this->engagements->suppressed($message) ? ['opens' => false, 'clicks' => false] : $this->engagements->tracking($message);
    }
}
