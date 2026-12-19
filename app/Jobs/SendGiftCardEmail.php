<?php

namespace App\Jobs;

use App\Services\Api\Loyalty\LoyaltyGiftCardMailer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Doc 21 Phase H2g: e-mails the gift cards an invoice sold to its customer,
 * once the payment that gave them is saved. It carries only the cards' ids:
 * their codes are read as it is sent, never kept in the queue. Tried three
 * times, a few minutes apart.
 */
class SendGiftCardEmail implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> seconds */
    public array $backoff = [60, 300];

    /** @param  list<int>  $cardIds */
    public function __construct(
        public int $workspaceId,
        public array $cardIds,
    ) {}

    public function handle(LoyaltyGiftCardMailer $mailer): void
    {
        $mailer->send($this->workspaceId, $this->cardIds);
    }
}
