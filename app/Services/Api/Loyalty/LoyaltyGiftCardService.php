<?php

namespace App\Services\Api\Loyalty;

use App\Models\User\Contact;
use App\Models\User\LoyaltyGiftCard;
use App\Models\User\LoyaltyGiftCardEntry;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\ContactRepository;
use App\Repositories\User\LoyaltyGiftCardEntryRepository;
use App\Repositories\User\LoyaltyGiftCardRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Services\User\Workspaces\WorkspaceSequence;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Doc 21 Phase H1a: Loyalty's gift cards (21.27) - issued by hand for a
 * value in the business's base currency, active or to be made active later,
 * with an optional last day and customer; listed and found by number,
 * customer or last four; made active, disabled and adjusted by
 * hand, each move of the balance an entry of its history; one never active
 * deleted. Gift cards are not loyalty points: a card holds money.
 *
 * Its code - sixteen letters and digits, from a secure random source - is
 * given in full once, when it is issued; after that, to whoever manages
 * gift cards, who asks for it, the asking logged, as is checking a code's
 * balance. Phase H2 sells cards and takes them as a payment.
 */
class LoyaltyGiftCardService
{
    public function __construct(
        protected LoyaltyGiftCardRepository $cards,
        protected LoyaltyGiftCardEntryRepository $entries,
        protected LoyaltyGiftCardLedger $ledger,
        protected ContactRepository $contacts,
        protected WorkspaceSequence $sequence,
        protected BusinessCalendar $calendar,
    ) {}

    public function list(Workspace $workspace, array $filters): LengthAwarePaginator
    {
        $today = $this->today($workspace);
        $page  = $this->cards->list($workspace, $filters, $today, (int) ($filters['page'] ?? 1));

        foreach ($page->items() as $card) {
            $card->currentState = $card->stateOn($today);
        }

        return $page;
    }

    public function find(Workspace $workspace, int $id): LoyaltyGiftCard
    {
        $card = $this->cards->findFor($workspace, $id) ?? abort(404, 'Gift card not found.');
        $card->currentState = $card->stateOn($this->today($workspace));

        return $card;
    }

    /** A page of card $id's history, the latest first. */
    public function entries(Workspace $workspace, int $id, int $page): LengthAwarePaginator
    {
        return $this->entries->page($this->find($workspace, $id), $page);
    }

    /**
     * A gift card issued for $data['value'] in the base currency: the card,
     * and its whole code - given here, this once.
     *
     * @return array{0: LoyaltyGiftCard, 1: string}
     */
    public function issue(Workspace $workspace, User $user, array $data): array
    {
        $today   = $this->today($workspace);
        $value   = bcadd((string) $data['value'], '0', 2);
        $contact = $this->customer($workspace, $data['contact_id'] ?? null);
        $this->lastDay($data['expires_on'] ?? null, $today);

        return DB::transaction(function () use ($workspace, $user, $data, $today, $value, $contact) {
            [$card, $code] = $this->make($workspace, $user, [
                'currency'     => $workspace->base_currency,
                'status'       => $data['status'],
                'activated_at' => $data['status'] === LoyaltyGiftCard::ACTIVE ? now() : null,
                'expires_on'   => $data['expires_on'] ?? null,
                'contact_id'   => $contact?->id,
                'notes'        => $this->notes($data['notes'] ?? null),
                'source'       => LoyaltyGiftCard::SOURCE_API,
            ], $value, $today);

            $to = $contact ? " to {$contact->name}" : '';
            ActivityLogService::record('created', "Issued gift card {$card->number} for {$this->ledger->money($workspace, $card, $value)}{$to}".($card->status === LoyaltyGiftCard::INACTIVE ? ', inactive' : ''), $card, ['source' => 'api']);

            return [$this->find($workspace, $card->id), LoyaltyGiftCard::written($code)];
        });
    }

    /**
     * Doc 21 Phase H2g: a card made worth $value on $day - its number, code
     * and first entry, which says $reason - from $card's own fields (currency,
     * status, its customer, its sale...): the card and its code, whole. Issued
     * by hand (issue()) or sold (LoyaltyGiftCardSales), in their transaction.
     *
     * @return array{0: LoyaltyGiftCard, 1: string}
     */
    public function make(Workspace $workspace, ?User $user, array $card, string $value, string $day, ?string $reason = null): array
    {
        $code = $this->newCode($workspace);
        $made = $this->cards->create([
            ...$card,
            'workspace_id'  => $workspace->id,
            'number'        => LoyaltyGiftCard::NUMBER_PREFIX.sprintf('%05d', $this->sequence->next($workspace->id, LoyaltyGiftCard::NUMBER_SEQUENCE)),
            'code'          => $code,
            'code_hash'     => LoyaltyGiftCard::hashOf($code),
            'last4'         => substr($code, -4),
            'initial_value' => $value,
            'balance'       => '0.00',
            'issued_on'     => $day,
            'created_by'    => $user?->id,
            'updated_by'    => $user?->id,
        ]);
        $this->ledger->post($workspace, $made, LoyaltyGiftCardEntry::ISSUED, $value, $day, $user, $reason !== null ? ['reason' => $reason] : [], 'value');

        return [$made, $code];
    }

    /** Card $id's last day, customer and notes changed. */
    public function update(Workspace $workspace, User $user, int $id, array $data): LoyaltyGiftCard
    {
        $card    = $this->find($workspace, $id);
        $contact = $this->customer($workspace, $data['contact_id'] ?? null, $card);
        $this->lastDay($data['expires_on'] ?? null, $this->today($workspace), $card);

        DB::transaction(function () use ($user, $card, $data, $contact) {
            $this->cards->update($card, [
                'expires_on' => $data['expires_on'] ?? null, 'contact_id' => $contact?->id, 'notes' => $this->notes($data['notes'] ?? null), 'updated_by' => $user->id,
            ]);

            ActivityLogService::record('updated', "Changed gift card {$card->number}", $card, ['source' => 'api']);
        });

        return $this->find($workspace, $id);
    }

    public function activate(Workspace $workspace, User $user, int $id): LoyaltyGiftCard
    {
        $card  = $this->find($workspace, $id);
        $today = $this->today($workspace);

        if ($card->status === LoyaltyGiftCard::ACTIVE) {
            throw ValidationException::withMessages(['status' => 'It is active already.']);
        }

        if ($card->expires_on !== null && $card->expires_on->toDateString() < $today) {
            throw ValidationException::withMessages(['status' => 'Its last day has passed: move it first.']);
        }

        return $this->status($workspace, $user, $card, LoyaltyGiftCard::ACTIVE, "Made gift card {$card->number} active");
    }

    public function disable(Workspace $workspace, User $user, int $id): LoyaltyGiftCard
    {
        $card = $this->find($workspace, $id);

        if ($card->status === LoyaltyGiftCard::DISABLED) {
            throw ValidationException::withMessages(['status' => 'It is disabled already.']);
        }

        return $this->status($workspace, $user, $card, LoyaltyGiftCard::DISABLED, "Disabled gift card {$card->number}");
    }

    /** $data['amount'] added to card $id's balance - or, with a minus, taken off - for $data['reason']. */
    public function adjust(Workspace $workspace, User $user, int $id, array $data): LoyaltyGiftCard
    {
        $this->find($workspace, $id);
        $today  = $this->today($workspace);
        $amount = bcadd((string) $data['amount'], '0', 2);
        $reason = trim((string) $data['reason']);

        DB::transaction(function () use ($workspace, $user, $id, $today, $amount, $reason) {
            $card = $this->cards->findLocked($workspace, $id) ?? abort(404, 'Gift card not found.');
            $this->ledger->post($workspace, $card, LoyaltyGiftCardEntry::ADJUSTED, $amount, $today, $user, ['reason' => $reason]);

            // A minus the money writes itself; a plus, here.
            $by = (bccomp($amount, '0', 2) > 0 ? '+' : '').$this->ledger->money($workspace, $card, $amount);
            ActivityLogService::record('updated', "Adjusted gift card {$card->number} by {$by}, to {$this->ledger->money($workspace, $card, (string) $card->balance)}: {$reason}", $card, ['source' => 'api']);
        });

        return $this->find($workspace, $id);
    }

    /** Card $id's whole code, for whoever manages gift cards - the asking logged. */
    public function code(Workspace $workspace, int $id): string
    {
        $card = $this->find($workspace, $id);

        ActivityLogService::record('viewed', "Showed gift card {$card->number}'s code", $card, ['source' => 'api']);

        return LoyaltyGiftCard::written($card->code);
    }

    /** The card with $code, however it was typed - what is left on it and where it stands - the checking logged. */
    public function check(Workspace $workspace, string $code): LoyaltyGiftCard
    {
        $code = LoyaltyGiftCard::normalize($code);
        $card = strlen($code) === LoyaltyGiftCard::CODE_LENGTH ? $this->cards->findByHash($workspace, LoyaltyGiftCard::hashOf($code)) : null;

        if ($card === null) {
            throw ValidationException::withMessages(['code' => 'No gift card has this code.']);
        }

        $card->currentState = $card->stateOn($this->today($workspace));
        ActivityLogService::record('viewed', "Checked gift card {$card->number}'s balance", $card, ['source' => 'api']);

        return $card;
    }

    /** Card $id deleted - only one never active: else it is kept, with its history. */
    public function delete(Workspace $workspace, int $id): void
    {
        $card = $this->find($workspace, $id);

        if ($card->activated_at !== null) {
            throw ValidationException::withMessages(['status' => 'It has been active: it is kept, with its history. Disable it instead.']);
        }

        DB::transaction(function () use ($card) {
            $this->cards->delete($card);

            ActivityLogService::record('deleted', "Deleted gift card {$card->number}", $card, ['source' => 'api']);
        });
    }

    private function status(Workspace $workspace, User $user, LoyaltyGiftCard $card, string $status, string $said): LoyaltyGiftCard
    {
        DB::transaction(function () use ($user, $card, $status, $said) {
            $this->cards->update($card, [
                'status' => $status, 'updated_by' => $user->id,
                'activated_at' => $card->activated_at ?? ($status === LoyaltyGiftCard::ACTIVE ? now() : null),
            ]);

            ActivityLogService::record('updated', $said, $card, ['source' => 'api']);
        });

        return $this->find($workspace, $card->id);
    }

    /** Contact $id, one of the business's active customers - or the card's own, as it is. */
    private function customer(Workspace $workspace, mixed $id, ?LoyaltyGiftCard $card = null): ?Contact
    {
        if ($id === null || $id === '') {
            return null;
        }

        if ($card !== null && $card->contact_id === (int) $id) {
            return $card->contact;
        }

        $contact = $this->contacts->findFor($workspace, (int) $id) ?? throw ValidationException::withMessages(['contact_id' => "Choose one of the business's customers."]);

        $refusal = match (true) {
            $contact->role === Contact::ROLE_SUPPLIER                  => "{$contact->name} is a supplier: choose a customer.",
            ! $contact->is_active || $contact->merged_into_id !== null => "{$contact->name} is deactivated: choose an active customer.",
            default                                                    => null,
        };

        return $refusal ? throw ValidationException::withMessages(['contact_id' => $refusal]) : $contact;
    }

    /** A last day not passed - or the card's own, as it is. */
    private function lastDay(?string $day, string $today, ?LoyaltyGiftCard $card = null): void
    {
        if ($day !== null && $day < $today && $card?->expires_on?->toDateString() !== $day) {
            throw ValidationException::withMessages(['expires_on' => 'Its last day cannot be one that has passed.']);
        }
    }

    private function notes(?string $notes): ?string
    {
        return filled($notes) ? trim($notes) : null;
    }

    /** Sixteen letters and digits from a secure random source, no other card of the business's having them. */
    private function newCode(Workspace $workspace): string
    {
        $alphabet = LoyaltyGiftCard::CODE_ALPHABET;

        for ($try = 0; $try < 5; $try++) {
            $code = '';

            for ($i = 0; $i < LoyaltyGiftCard::CODE_LENGTH; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }

            if (! $this->cards->hashTaken($workspace, LoyaltyGiftCard::hashOf($code))) {
                return $code;
            }
        }

        throw new RuntimeException('No free gift card code was found.');
    }

    private function today(Workspace $workspace): string
    {
        return $this->calendar->today($workspace)->toDateString();
    }
}
