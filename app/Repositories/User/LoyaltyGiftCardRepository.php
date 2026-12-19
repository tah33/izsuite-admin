<?php

namespace App\Repositories\User;

use App\Models\User\LoyaltyGiftCard;
use App\Models\User\Workspace;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/** Doc 21 Phase H1a: the queries for Loyalty's gift cards (21.27). */
class LoyaltyGiftCardRepository
{
    public const PER_PAGE = 25;

    private const PEOPLE = 'id,first_name,last_name';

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

    public function findFor(Workspace $workspace, int $id): ?LoyaltyGiftCard
    {
        return LoyaltyGiftCard::query()
            ->where('workspace_id', $workspace->id)
            ->with(['contact:id,name', 'creator:'.self::PEOPLE, 'updater:'.self::PEOPLE])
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
