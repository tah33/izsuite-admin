<?php

namespace App\Services\Api\Loyalty;

use App\Mail\RecordMail;
use App\Models\User\LoyaltyGiftCard;
use App\Repositories\User\EmailSettingRepository;
use App\Repositories\User\LoyaltyGiftCardRepository;
use App\Services\Api\Documents\EmailSettingService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

/**
 * Doc 21 Phase H2g: the gift cards an invoice sold, e-mailed to its customer
 * once the payment that gave them is saved - each card's number, value and
 * whole code, under the business's sender name, replies going to the
 * business. The codes are read as it is sent: the queued job carries only
 * the cards' ids. A card taken back meanwhile is left out; none left, or no
 * e-mail address on the invoice, and nothing is sent.
 */
class LoyaltyGiftCardMailer
{
    public function __construct(
        protected LoyaltyGiftCardRepository $cards,
        protected EmailSettingRepository $emailSettings,
        protected EmailSettingService $emailSettingService,
        protected LoyaltyGiftCardLedger $ledger,
    ) {}

    /** @param  list<int>  $ids */
    public function send(int $workspaceId, array $ids): void
    {
        $cards   = $this->cards->soldWithCodes($workspaceId, $ids);
        $invoice = $cards->first()?->sale;
        $email   = $invoice?->customer_snapshot['email'] ?? null;

        if (! $invoice || blank($email)) {
            return;
        }

        $workspace = $cards->first()->workspace;
        $setting   = $this->emailSettings->forWorkspace($workspace);
        $sender    = $this->emailSettingService->senderName($workspace, $setting);
        $subject   = ($cards->count() > 1 ? 'Your gift cards from ' : 'Your gift card from ').$sender;

        Mail::to($email)->send(new RecordMail($subject, $this->body($cards, $invoice->number, $invoice->customer_snapshot['name'] ?? null, $sender), $sender, $this->emailSettingService->replyTo($workspace, $setting), []));
    }

    /** The e-mail's text: each card with its value and code, and how to keep and spend it. */
    private function body(Collection $cards, string $invoice, ?string $customer, string $sender): string
    {
        $many  = $cards->count() > 1;
        $lines = [
            'Dear '.($customer ?: 'customer').',',
            '',
            'Thank you for buying '.($many ? "{$cards->count()} gift cards" : 'a gift card')." on invoice {$invoice}. ".($many ? 'They are' : 'It is').' ready to use:',
        ];

        foreach ($cards as $card) {
            array_push($lines, '', "Gift card {$card->number}, worth {$this->ledger->money($card->workspace, $card, (string) $card->initial_value)}", 'Code: '.LoyaltyGiftCard::written($card->code));
        }

        array_push($lines, '', 'Give the code when you pay with '.($many ? 'a card' : 'the card').'. Keep it safe: whoever has it can spend the card.', '', $sender);

        return implode("\n", $lines);
    }
}
