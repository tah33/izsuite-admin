<?php

namespace App\Repositories\User;

use App\Models\User\Audience;
use App\Models\User\Contact;
use App\Models\User\Workspace;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Audiences and the contacts in static ones (Doc 21 Phase B2a). */
class AudienceRepository
{
    private const MEMBERS = 'audience_contacts';

    /** A page of the business's audiences by name, each with how many contacts are in it - those matching $search only. */
    public function list(Workspace $workspace, ?string $search, int $page): LengthAwarePaginator
    {
        return Audience::query()
            ->where('workspace_id', $workspace->id)
            ->when(filled($search), fn ($query) => $query->where('name', 'like', '%'.addcslashes(trim($search), '%_\\').'%'))
            ->withCount('contacts as members_count')
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(25, ['*'], 'page', $page);
    }

    /** Audience $id of the business, with how many contacts are in it. */
    public function findFor(Workspace $workspace, int $id): ?Audience
    {
        return Audience::query()->where('workspace_id', $workspace->id)->withCount('contacts as members_count')->find($id);
    }

    /** Whether another of the business's audiences has $name, whatever its case. */
    public function nameTaken(Workspace $workspace, string $name, ?int $except = null): bool
    {
        return Audience::query()
            ->where('workspace_id', $workspace->id)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))
            ->exists();
    }

    public function create(array $data): Audience
    {
        return Audience::query()->create($data);
    }

    public function update(Audience $audience, array $data): Audience
    {
        $audience->update($data);

        return $audience;
    }

    /** The audience gone, with its list: its contacts stay as they are. */
    public function delete(Audience $audience): void
    {
        DB::table(self::MEMBERS)->where('audience_id', $audience->id)->delete();
        $audience->delete();
    }

    /**
     * A page of the audience's contacts by name, archived ones too, each with
     * when it was put in - those whose name, e-mail or phone has $search.
     */
    public function members(Audience $audience, ?string $search, int $page): LengthAwarePaginator
    {
        $search = filled($search) ? '%'.addcslashes(trim($search), '%_\\').'%' : null;

        return Contact::query()
            ->join(self::MEMBERS, self::MEMBERS.'.contact_id', '=', 'contacts.id')
            ->where(self::MEMBERS.'.audience_id', $audience->id)
            ->when($search, fn ($query) => $query->where(fn ($match) => $match
                ->where('contacts.name', 'like', $search)
                ->orWhere('contacts.email', 'like', $search)
                ->orWhere('contacts.phone', 'like', $search)))
            ->orderBy('contacts.name')
            ->orderBy('contacts.id')
            ->select(['contacts.id', 'contacts.name', 'contacts.email', 'contacts.phone', 'contacts.contact_type', 'contacts.is_active', self::MEMBERS.'.added_at'])
            ->paginate(25, ['*'], 'page', $page);
    }

    /** Contact $contactId put in the audience by user $userId - false when it was in it already. */
    public function addMember(Audience $audience, int $contactId, ?int $userId): bool
    {
        return DB::table(self::MEMBERS)->insertOrIgnore([
            'audience_id' => $audience->id,
            'contact_id'  => $contactId,
            'added_by'    => $userId,
            'added_at'    => now(),
        ]) === 1;
    }

    /** Contact $contactId taken out of the audience - false when it was not in it. */
    public function removeMember(Audience $audience, int $contactId): bool
    {
        return DB::table(self::MEMBERS)->where('audience_id', $audience->id)->where('contact_id', $contactId)->delete() === 1;
    }

    /**
     * The ids of the audience's contacts, as a subquery for whereIn() - what
     * its preview counts among (MarketingConsentRepository::channelStatuses()).
     */
    public function memberIds(Audience $audience): Closure
    {
        return fn (Builder $query) => $query->select('contact_id')->from(self::MEMBERS)->where('audience_id', $audience->id);
    }
}
