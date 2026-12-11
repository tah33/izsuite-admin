<?php

namespace App\Http\Resources\Subscriptions;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What pausing a subscription would do (Doc 20 Phase E2a): from today, the
 * day it is expected to resume, and its invoices meanwhile - its billing
 * stopped: its next period begun before today, still billed; those that
 * begin while it is paused, not billed (until and periods none: until it is
 * resumed by hand); its next invoice once it resumes on its day. Its
 * billing continued: its next invoice, as before. Phase E2b: its term
 * extended - the period it is paused in, going on after it resumes for the
 * days it has left (until and days none: by the days it is paused).
 */
class CustomerSubscriptionPausePreviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $quote = $this->resource;

        return [
            'paused_on'    => $quote['paused_on'],
            'resumes_on'   => $quote['resumes_on'],
            'billing'      => $quote['billing'],
            'access'       => $quote['access'],
            'still_billed' => $quote['still_billed'],
            'not_billed'   => $quote['not_billed'],
            'extended'     => $quote['extended'],
            'next_invoice' => $quote['next_invoice'],
        ];
    }
}
