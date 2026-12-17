<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A campaign's engagement (Doc 21 Phase D1, 21.16): its e-mails sent; how
 * many were opened (an estimate), had a link clicked or led to an
 * unsubscribe - each as a rate of those sent, opens and clicks with how
 * many there were in all; its links by clicks; and what Settings track.
 */
class MarketingCampaignEngagementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $engagement = $this->resource;

        return [
            'sent'         => $engagement['sent'],
            'opens'        => $this->figure($engagement['opens'], true),
            'clicks'       => $this->figure($engagement['clicks'], true),
            // Phase D2a: storefront visits - its clicks on to the business's own storefront.
            'visits'       => $this->figure($engagement['visits'], true),
            'unsubscribes' => $this->figure($engagement['unsubscribes'], false),
            'links'        => $engagement['links']->map(fn (object $link) => [
                'url'    => $link->url,
                'clicks' => (int) $link->total,
                'unique' => (int) $link->messages,
            ])->values(),
            'tracking'     => $engagement['tracking'],
        ];
    }

    /** $figure's e-mails and rate - with how many there were in all, where one e-mail can have several. */
    private function figure(array $figure, bool $total): array
    {
        return [
            'unique' => $figure['unique'],
            ...($total ? ['total' => $figure['total']] : []),
            'rate'   => $figure['rate'],
        ];
    }
}
