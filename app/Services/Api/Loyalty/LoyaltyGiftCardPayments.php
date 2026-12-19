<?php

namespace App\Services\Api\Loyalty;

use App\Enums\DocumentType;
use App\Models\User\LoyaltyGiftCard;
use App\Models\User\LoyaltyGiftCardEntry;
use App\Models\User\SalesDocument;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\Shared\RowLockRepository;
use App\Repositories\User\LoyaltyGiftCardEntryRepository;
use App\Repositories\User\LoyaltyGiftCardRepository;
use App\Services\Api\Sales\InvoiceSettlement;
use App\Services\Api\Sales\SalesDocumentService;
use App\Services\Sales\SalesDocumentRules;
use App\Services\Shared\ActivityLogService;
use App\Services\User\Apps\WorkspaceApps;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Doc 21 Phase H2a: gift cards taken as a payment on Sales invoices (section
 * 21.27). A card found by its code, active, in the invoice's currency, pays
 * no more than it has left nor than the invoice owes - its value moved from
 * the card in its history, linked to the invoice, which it settles as the
 * credit applied to it does: no money comes into an account, and none goes
 * out again as a refund. Given back, the value returns to the card - whatever
 * stands of it now - and the invoice owes it again. Taken while the Loyalty
 * app is on, under Record Payments; given back under Reverse Payments.
 */
class LoyaltyGiftCardPayments
{
    /** What a card that is not active is refused, by where it stands. */
    private const NOT_ACTIVE = [
        LoyaltyGiftCard::INACTIVE => 'It is not active yet: make it active first.',
        LoyaltyGiftCard::USED     => 'Nothing is left on it.',
        LoyaltyGiftCard::EXPIRED  => 'Its last day has passed.',
        LoyaltyGiftCard::DISABLED => 'It is disabled.',
    ];

    public function __construct(
        protected SalesDocumentService $salesDocumentService,
        protected SalesDocumentRules $salesDocumentRules,
        protected InvoiceSettlement $invoiceSettlement,
        protected RowLockRepository $rows,
        protected LoyaltyGiftCardRepository $cards,
        protected LoyaltyGiftCardEntryRepository $entries,
        protected LoyaltyGiftCardLedger $ledger,
    ) {}

    /** $data is validated (see PayByGiftCardRequest): the card's code and the amount it pays. */
    public function pay(Workspace $workspace, User $user, int $invoiceId, array $data): LoyaltyGiftCardEntry
    {
        $invoice = $this->salesDocumentService->find($workspace, DocumentType::Invoice, $invoiceId);
        $today   = $this->salesDocumentService->today($workspace);

        if (! WorkspaceApps::for($workspace)->has('loyalty')) {
            throw ValidationException::withMessages(['code' => 'Gift cards are taken while the Loyalty app is on.']);
        }

        $this->refuseUnlessPayable($invoice, $today);

        $code  = LoyaltyGiftCard::normalize((string) $data['code']);
        $found = strlen($code) === LoyaltyGiftCard::CODE_LENGTH ? $this->cards->findByHash($workspace, LoyaltyGiftCard::hashOf($code)) : null;

        if ($found === null) {
            throw ValidationException::withMessages(['code' => 'No gift card has this code.']);
        }

        $amount = Decimal::round((string) $data['amount']);

        $payment = DB::transaction(function () use ($workspace, $user, $invoice, $found, $today, $amount) {
            // What it has left and what the invoice owes, read again with both locked: a payment made meanwhile counts.
            $invoice = $this->rows->lock($invoice);
            $this->refuseUnlessPayable($invoice, $today);
            $card    = $this->cards->findLocked($workspace, $found->id);
            $state   = $card->stateOn($today);

            if ($state !== LoyaltyGiftCard::ACTIVE) {
                throw ValidationException::withMessages(['code' => self::NOT_ACTIVE[$state] ?? 'It cannot be used.']);
            }

            if ($card->currency !== $invoice->currency) {
                throw ValidationException::withMessages(['code' => "It holds {$card->currency}: it pays invoices in {$card->currency} alone."]);
            }

            if (bccomp($amount, (string) $card->balance, 2) > 0) {
                throw ValidationException::withMessages(['amount' => "It has {$this->ledger->money($workspace, $card, (string) $card->balance)} left: take no more from it."]);
            }

            if (bccomp($amount, (string) $invoice->balance_due, 2) > 0) {
                throw ValidationException::withMessages(['amount' => "Invoice {$invoice->number} owes {$this->ledger->money($workspace, $card, (string) $invoice->balance_due)}: take no more."]);
            }

            $entry = $this->ledger->post($workspace, $card, LoyaltyGiftCardEntry::REDEEMED, bcmul($amount, '-1', 2), $today, $user, ['sales_document_id' => $invoice->id]);

            $this->invoiceSettlement->settle($invoice);

            ActivityLogService::record('redeemed', "Took {$this->ledger->money($workspace, $card, $amount)} from gift card {$card->number} for invoice {$invoice->number}", $card, ['source' => 'api']);

            return $entry;
        });

        return $this->shown($invoice, $payment->id);
    }

    /** One of $invoiceId's gift card payments given back to its card: the invoice owes it again. */
    public function giveBack(Workspace $workspace, User $user, int $invoiceId, int $paymentId): LoyaltyGiftCardEntry
    {
        $invoice = $this->salesDocumentService->find($workspace, DocumentType::Invoice, $invoiceId);
        $today   = $this->salesDocumentService->today($workspace);

        DB::transaction(function () use ($workspace, $user, $invoice, $paymentId, $today) {
            $invoice = $this->rows->lock($invoice);
            $payment = $this->entries->findPayment($invoice, $paymentId) ?? abort(404, 'Gift card payment not found.');

            if ($payment->restoring !== null) {
                throw ValidationException::withMessages(['payment' => 'It has been given back already.']);
            }

            $card   = $this->cards->findLocked($workspace, $payment->gift_card_id);
            $amount = bcmul((string) $payment->amount, '-1', 2);

            $this->ledger->post($workspace, $card, LoyaltyGiftCardEntry::RESTORED, $amount, $today, $user, ['sales_document_id' => $invoice->id, 'restores_entry_id' => $payment->id], 'payment');

            $this->invoiceSettlement->settle($invoice);

            ActivityLogService::record('restored', "Gave {$this->ledger->money($workspace, $card, $amount)} back to gift card {$card->number} from invoice {$invoice->number}", $card, ['source' => 'api']);
        });

        return $this->shown($invoice, $paymentId);
    }

    /** Refused unless $invoice takes a payment today: issued, and still owing. */
    private function refuseUnlessPayable(SalesDocument $invoice, string $today): void
    {
        if (! $this->salesDocumentRules->allows($invoice, 'record_payment', $today)) {
            throw ValidationException::withMessages(['amount' => 'Only an issued invoice with something still to pay takes a payment.']);
        }
    }

    /** $invoice's gift card payment $id as the answer shows it. */
    private function shown(SalesDocument $invoice, int $id): LoyaltyGiftCardEntry
    {
        return $this->entries->paymentsOf($invoice)->firstWhere('id', $id);
    }
}
