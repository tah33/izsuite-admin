<?php

namespace App\Services\Api\Marketing;

use App\Models\User\MarketingCampaignMessage;
use App\Models\User\MarketingEngagement;
use App\Repositories\User\MarketingEngagementRepository;
use App\Repositories\User\StorefrontRepository;
use App\Services\Api\Ecommerce\StorefrontDomainService;
use Illuminate\Support\Str;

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
    public function __construct(
        protected MarketingEngagementRepository $engagements,
        protected StorefrontRepository $storefronts,
        protected StorefrontDomainService $domains,
        protected MarketingCampaignResponses $responses,
    ) {}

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

            // Phase D3a: a response, followed up in CRM as its campaign says (21.32).
            $this->responses->responded($message, $url);

            // Phase D2a: on to the business's own storefront - a visit (21.16) - carrying the campaign for the order it brings (21.17).
            if ($this->storefront($message, $url)) {
                $this->engagements->record($message, MarketingEngagement::VISIT, $url);

                return $this->withCampaign($url, $token);
            }
        }

        return $url;
    }

    /**
     * Whether $url is a page of $message's business's own storefront: at
     * izSuite's store address (FRONTEND_URL/store/{code}), its izSuite
     * subdomain or one of its verified domains.
     */
    private function storefront(MarketingCampaignMessage $message, string $url): bool
    {
        $link     = parse_url($url);
        $frontend = parse_url((string) config('app.frontend_url'));
        $host     = Str::lower($link['host'] ?? '');
        $base     = rtrim($frontend['path'] ?? '', '/');

        if ($host === '') {
            return false;
        }

        $store = $host === Str::lower($frontend['host'] ?? '') && ($link['port'] ?? null) === ($frontend['port'] ?? null)
            ? (preg_match('#^'.preg_quote($base, '#').'/store/([^/]+)#', $link['path'] ?? '', $match) ? $this->storefronts->findByCode($match[1]) : null)
            : ($this->domains->answersFor($host)['storefront'] ?? null);

        return $store !== null && (int) $store->workspace_id === (int) $message->workspace_id;
    }

    /** $url carrying the campaign e-mail's token for the storefront to keep (izc), any fragment kept last. */
    private function withCampaign(string $url, string $token): string
    {
        [$address, $fragment] = array_pad(explode('#', $url, 2), 2, null);
        $address .= (str_contains($address, '?') ? '&' : '?').'izc='.$token;

        return $fragment !== null ? "{$address}#{$fragment}" : $address;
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
