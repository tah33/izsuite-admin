<?php

namespace App\Jobs;

use App\Services\Api\Marketing\FeedbackDelivery;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * E-mails a contact asked for feedback (Doc 21 Phase I1a) - its link made as
 * it is sent, so no token rides in the queue. Tried three times, a few
 * minutes apart; then the request says it was not sent.
 */
class SendFeedbackRequest implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> seconds */
    public array $backoff = [60, 300];

    public function __construct(public int $requestId) {}

    public function handle(FeedbackDelivery $delivery): void
    {
        $delivery->deliver($this->requestId);
    }

    public function failed(?Throwable $e): void
    {
        app(FeedbackDelivery::class)->gaveUp($this->requestId);
    }
}
