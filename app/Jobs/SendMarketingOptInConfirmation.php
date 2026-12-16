<?php

namespace App\Jobs;

use App\Services\Api\Marketing\MarketingOptInConfirmations;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * E-mails a customer whose consent to marketing by e-mail waits for them
 * (Doc 21 Phase A2c), asking them to confirm it - its link made as it is
 * sent, so no token rides in the queue. Tried three times, a few minutes
 * apart.
 */
class SendMarketingOptInConfirmation implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> seconds */
    public array $backoff = [60, 300];

    public function __construct(public int $consentId) {}

    public function handle(MarketingOptInConfirmations $confirmations): void
    {
        $confirmations->deliver($this->consentId);
    }
}
