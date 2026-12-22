<?php

namespace App\Repositories\User;

use App\Models\User\LoyaltyGiftCard;
use App\Models\User\SalesDocument;
use App\Models\User\Workspace;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Doc 21 Phase H1a: the queries for Loyalty's gift cards (21.27). */
class LoyaltyGiftCardRepository
{
    public const PER_PAGE = 25;

    private const PEOPLE = 'id,first_name,last_name';

    // Doc 21 Phase H2g: a card sold, as its invoice reads it - never its code.
    private const SOLD = ['id', 'workspace_id', 'number', 'last4', 'currency', 'initial_value', 'balance', 'status', 'expires_on', 'sales_document_line_id', 'taken_back_at'];

    /**
     * A page of $workspace's gift cards, the latest first: found by number,
     * customer or last four ($filters['search']) and by where they stand on
     * $today ($filters['status']).
     */
    public function list(Workspace $workspace, array $filters, string $today, int $page): LengthAwarePaginator
    {
        $search = trim((string) ($filters['search'] ?? ''));

        return LoyaltyGiftCard::query()
            ->where('workspace_id', $workspace->id)
            ->when($search !== '', fn (Builder $query) => $this->found($query, $search))
            ->when($filters['status'] ?? null, fn (Builder $query, string $state) => $this->inState($query, $state, $today))
            ->with('contact:id,name')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);
    }

    /** Doc 21 Phase J5a: how many of $workspace's gift cards can be spent on $today - those list() has Active. */
    public function spendableCount(Workspace $workspace, string $today): int
    {
        return $this->inState(LoyaltyGiftCard::query()->where('workspace_id', $workspace->id), LoyaltyGiftCard::ACTIVE, $today)->count();
    }

    public function findFor(Workspace $workspace, int $id): ?LoyaltyGiftCard
    {
        return LoyaltyGiftCard::query()
            ->where('workspace_id', $workspace->id)
            ->with(['contact:id,name', 'sale:id,number', 'creator:'.self::PEOPLE, 'updater:'.self::PEOPLE])
            ->find($id);
    }

    /** $workspace's gift card $id, locked until the transaction ends. */
    public function findLocked(Workspace $workspace, int $id): ?LoyaltyGiftCard
    {
        return LoyaltyGiftCard::query()->where('workspace_id', $workspace->id)->lockForUpdate()->find($id);
    }

    /** $workspace's gift card whose code has $hash, with its customer. */
    public function findByHash(Workspace $workspace, string $hash): ?LoyaltyGiftCard
    {
        return LoyaltyGiftCard::query()->where('workspace_id', $workspace->id)->where('code_hash', $hash)->with('contact:id,name')->first();
    }

    /** Whether one of $workspace's gift cards has a code with $hash. */
    public function hashTaken(Workspace $workspace, string $hash): bool
    {
        return LoyaltyGiftCard::query()->where('workspace_id', $workspace->id)->where('code_hash', $hash)->exists();
    }

    /** Doc 21 Phase H2g: the cards sold on $invoice, those taken back too, the first made first. */
    public function soldOn(SalesDocument $invoice): Collection
    {
        return LoyaltyGiftCard::query()->where('sales_document_id', $invoice->id)->orderBy('id')->get(self::SOLD);
    }

    /** Doc 21 Phase H2g: the cards sold on $invoice that stand - not taken back by its credit, nor by it voided. */
    public function standingOf(SalesDocument $invoice): Collection
    {
        return LoyaltyGiftCard::query()->where('sales_document_id', $invoice->id)->whereNull('taken_back_at')->orderBy('id')->get(self::SOLD);
    }

    /** Doc 21 Phase H2i: the cards sold on $invoice that stand, with their codes - for the till's answer and its receipt's first copy. */
    public function standingWithCodes(SalesDocument $invoice): Collection
    {
        return LoyaltyGiftCard::query()->where('sales_document_id', $invoice->id)->whereNull('taken_back_at')->orderBy('id')->get([...self::SOLD, 'code']);
    }

    /** Doc 21 Phase H2g: cards $ids of workspace $workspaceId that stand, with their codes, their business and the invoice that sold them - to be e-mailed. */
    public function soldWithCodes(int $workspaceId, array $ids): Collection
    {
        return LoyaltyGiftCard::query()
            ->where('workspace_id', $workspaceId)
            ->whereKey($ids)
            ->whereNull('taken_back_at')
            ->with(['workspace', 'sale:id,number,customer_snapshot'])
            ->orderBy('id')
            ->get();
    }

    public function create(array $data): LoyaltyGiftCard
    {
        return LoyaltyGiftCard::query()->create($data);
    }

    public function update(LoyaltyGiftCard $card, array $data): void
    {
        $card->update($data);
    }

    public function delete(LoyaltyGiftCard $card): void
    {
        $card->delete();
    }

    /** By number or customer, or by its last four - never its whole code, which a GET would leave in addresses and logs: that is checked by POST. */
    private function found(Builder $query, string $search): void
    {
        $code = LoyaltyGiftCard::normalize($search);
        $like = '%'.addcslashes($search, '%_\\').'%';

        $query->where(function (Builder $query) use ($code, $like) {
            $query->where('number', 'like', $like)->orWhereHas('contact', fn (Builder $contact) => $contact->where('name', 'like', $like));

            if (strlen($code) === 4) {
                $query->orWhere('last4', $code);
            }
        });
    }

    /** Where it stands on $today, as LoyaltyGiftCard::stateOn() says - its last day compared as a day. */
    private function inState(Builder $query, string $state, string $today): Builder
    {
        $running = fn (Builder $query) => $query->whereNull('expires_on')->orWhereDate('expires_on', '>=', $today);

        return match ($state) {
            LoyaltyGiftCard::EXPIRED => $query->where('status', LoyaltyGiftCard::ACTIVE)->whereNotNull('expires_on')->whereDate('expires_on', '<', $today),
            LoyaltyGiftCard::USED    => $query->where('status', LoyaltyGiftCard::ACTIVE)->where('balance', '<=', 0)->where($running),
            LoyaltyGiftCard::ACTIVE  => $query->where('status', LoyaltyGiftCard::ACTIVE)->where('balance', '>', 0)->where($running),
            default                  => $query->where('status', $state),
        };
    }
}
