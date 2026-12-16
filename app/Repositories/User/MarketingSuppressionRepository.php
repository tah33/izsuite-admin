<?php

namespace App\Repositories\User;

use App\Models\User\Contact;
use App\Models\User\MarketingSuppression;
use App\Models\User\Workspace;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/** The suppression list's queries (Doc 21 section 21.7 - Phase A2a). */
class MarketingSuppressionRepository
{
    private const SHOWN_WITH = ['contact:id,name', 'adder:id,first_name,last_name', 'remover:id,first_name,last_name'];

    /**
     * A page of $workspace's list, the latest first: those standing, or -
     * $filters['state'] removed - those removed; on $filters['channel'] if
     * given, and matching $filters['search'] in the address or the
     * contact's name.
     */
    public function page(Workspace $workspace, array $filters, int $perPage = 15): LengthAwarePaginator
    {
        $removed = ($filters['state'] ?? 'active') === 'removed';
        $search  = trim((string) ($filters['search'] ?? ''));

        return MarketingSuppression::query()
            ->where('workspace_id', $workspace->id)
            ->when($removed, fn (Builder $query) => $query->whereNotNull('removed_at'), fn (Builder $query) => $query->whereNull('removed_at'))
            ->when($filters['channel'] ?? null, fn (Builder $query, string $channel) => $query->where('channel', $channel))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $match) => $match
                ->where('address', 'like', '%'.mb_strtolower($search).'%')
                ->orWhereHas('contact', fn (Builder $contact) => $contact->where('name', 'like', "%{$search}%"))))
            ->with(self::SHOWN_WITH)
            ->orderByDesc($removed ? 'removed_at' : 'created_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    public function findFor(Workspace $workspace, int $id): ?MarketingSuppression
    {
        return MarketingSuppression::query()->where('workspace_id', $workspace->id)->with(self::SHOWN_WITH)->find($id);
    }

    /** The entry standing on $channel for $address - or, with none, for contact $contactId alone. */
    public function standing(Workspace $workspace, string $channel, ?string $address, ?int $contactId): ?MarketingSuppression
    {
        return MarketingSuppression::query()
            ->where('workspace_id', $workspace->id)
            ->where('channel', $channel)
            ->whereNull('removed_at')
            ->when($address !== null, fn (Builder $query) => $query->where('address', $address), fn (Builder $query) => $query->whereNull('address')->where('contact_id', $contactId))
            ->first();
    }

    /**
     * The entries standing that reach $contact: on any channel for them, by
     * e-mail for their address, and by SMS, messaging apps or phone for
     * their phone or alternative phone.
     */
    public function standingFor(Workspace $workspace, Contact $contact): Collection
    {
        $email  = MarketingSuppression::normalize('email', $contact->email);
        $phones = array_values(array_filter([MarketingSuppression::normalize('phone', $contact->phone), MarketingSuppression::normalize('phone', $contact->alt_phone)]));

        return MarketingSuppression::query()
            ->where('workspace_id', $workspace->id)
            ->whereNull('removed_at')
            ->where(fn (Builder $match) => $match->where('contact_id', $contact->id)
                ->when($email !== null, fn (Builder $query) => $query->orWhere(fn (Builder $byEmail) => $byEmail->where('channel', 'email')->where('address', $email)))
                ->when($phones !== [], fn (Builder $query) => $query->orWhere(fn (Builder $byPhone) => $byPhone->whereIn('channel', MarketingSuppression::PHONE_CHANNELS)->whereIn('address', $phones))))
            ->with(self::SHOWN_WITH)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();
    }

    public function create(array $attributes): MarketingSuppression
    {
        return MarketingSuppression::query()->create($attributes)->load(self::SHOWN_WITH);
    }

    public function update(MarketingSuppression $suppression, array $attributes): MarketingSuppression
    {
        $suppression->update($attributes);

        return $suppression->load(self::SHOWN_WITH);
    }
}
