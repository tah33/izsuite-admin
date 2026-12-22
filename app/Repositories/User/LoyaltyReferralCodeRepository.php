<?php

namespace App\Repositories\User;

use App\Models\User\Contact;
use App\Models\User\LoyaltyReferral;
use App\Models\User\LoyaltyReferralCode;
use App\Models\User\Workspace;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/** Doc 21 Phase H3a: the queries on referrers' codes. */
class LoyaltyReferralCodeRepository
{
    public const PER_PAGE = 25;

    private const CONTACT = 'id,name,email,phone,alt_phone,merged_into_id';

    /** A page of $workspace's referrers, the newest first: by code or their name, blocked or not, or one customer's - each with the referrals they made that stand, and those rewarded. */
    public function list(Workspace $workspace, array $filters, int $page): LengthAwarePaginator
    {
        $search  = $filters['search'] ?? null;
        $blocked = $filters['blocked'] ?? null;
        $contact = $filters['contact_id'] ?? null;

        return $this->counted(LoyaltyReferralCode::query())
            ->where('workspace_id', $workspace->id)
            ->when(filled($search), function (Builder $query) use ($search) {
                $like = '%'.addcslashes(trim($search), '%_\\').'%';

                $query->where(fn (Builder $query) => $query->where('code', 'like', $like)->orWhereHas('contact', fn (Builder $query) => $query->where('name', 'like', $like)));
            })
            ->when($blocked !== null, fn (Builder $query) => (bool) $blocked ? $query->whereNotNull('blocked_at') : $query->whereNull('blocked_at'))
            ->when($contact !== null, fn (Builder $query) => $query->where('contact_id', (int) $contact))
            ->with('contact:id,name,email')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);
    }

    public function findFor(Workspace $workspace, int $id): ?LoyaltyReferralCode
    {
        return $this->counted(LoyaltyReferralCode::query())
            ->where('workspace_id', $workspace->id)
            ->with(['contact:id,name,email', 'blocker:id,first_name,last_name'])
            ->find($id);
    }

    /** $workspace's code of contact $contactId, if they have one - with the referrals they made that stand, and those rewarded. */
    public function forContact(int $workspaceId, int $contactId): ?LoyaltyReferralCode
    {
        return $this->counted(LoyaltyReferralCode::query())->where('workspace_id', $workspaceId)->where('contact_id', $contactId)->first();
    }

    /** $workspace's code $code, in capitals, with its referrer's details to compare - those of the contact they were merged into, once they were (Phase J5b). */
    public function findByCode(int $workspaceId, string $code): ?LoyaltyReferralCode
    {
        $found = LoyaltyReferralCode::query()->where('workspace_id', $workspaceId)->where('code', $code)->with('contact:'.self::CONTACT)->first();

        while ($found?->contact?->merged_into_id) {
            $found->setRelation('contact', Contact::query()->find($found->contact->merged_into_id, explode(',', self::CONTACT)));
        }

        return $found;
    }

    /** $code as it is now, locked until the transaction ends. */
    public function locked(LoyaltyReferralCode $code): ?LoyaltyReferralCode
    {
        return LoyaltyReferralCode::query()->lockForUpdate()->find($code->id);
    }

    public function codeTaken(int $workspaceId, string $code): bool
    {
        return LoyaltyReferralCode::query()->where('workspace_id', $workspaceId)->where('code', $code)->exists();
    }

    public function create(array $data): LoyaltyReferralCode
    {
        return LoyaltyReferralCode::create($data);
    }

    public function update(LoyaltyReferralCode $code, array $data): void
    {
        $code->update($data);
    }

    /** $query with each code's referrals that stand - not ruled out - and those rewarded. */
    private function counted(Builder $query): Builder
    {
        return $query->withCount([
            'referrals as referrals_count' => fn (Builder $query) => $query->where('status', '!=', LoyaltyReferral::DISQUALIFIED),
            'referrals as rewarded_count'  => fn (Builder $query) => $query->where('status', LoyaltyReferral::REWARDED),
        ]);
    }
}
