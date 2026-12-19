<?php

namespace App\Repositories\User;

use App\Enums\DocumentType;
use App\Enums\SalesDocumentStatus;
use App\Models\User\EcommerceOrder;
use App\Models\User\LoyaltyReferral;
use App\Models\User\SalesDocument;
use App\Models\User\Workspace;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/** Doc 21 Phase H3a: the queries on referrals - and on whether a customer is a new one. */
class LoyaltyReferralRepository
{
    public const PER_PAGE = 25;

    /** A page of $workspace's referrals, the newest first: by status, programme or referrer, and by code or either customer's name. */
    public function list(Workspace $workspace, array $filters, int $page): LengthAwarePaginator
    {
        $search = $filters['search'] ?? null;

        return LoyaltyReferral::query()
            ->where('workspace_id', $workspace->id)
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
            ->when($filters['programme_id'] ?? null, fn (Builder $query, $id) => $query->where('referral_programme_id', (int) $id))
            ->when($filters['referrer_id'] ?? null, fn (Builder $query, $id) => $query->where('referral_code_id', (int) $id))
            ->when(filled($search), function (Builder $query) use ($search) {
                $like = '%'.addcslashes(trim($search), '%_\\').'%';

                $query->where(fn (Builder $query) => $query->where('code', 'like', $like)
                    ->orWhereHas('referrer', fn (Builder $query) => $query->where('name', 'like', $like))
                    ->orWhereHas('referred', fn (Builder $query) => $query->where('name', 'like', $like)));
            })
            ->with(['programme:id,name', 'referrer:id,name', 'referred:id,name', 'order:id,number', 'invoice:id,number'])
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);
    }

    public function create(array $data): LoyaltyReferral
    {
        return LoyaltyReferral::create($data);
    }

    public function update(LoyaltyReferral $referral, array $data): void
    {
        $referral->update($data);
    }

    /** The referral online order $order carries, if it does. */
    public function forOrder(EcommerceOrder $order): ?LoyaltyReferral
    {
        return LoyaltyReferral::query()->where('ecommerce_order_id', $order->id)->first();
    }

    /** How many referrals under programme $programmeId stand - not ruled out: by code $codeId alone, when given. */
    public function standing(int $programmeId, ?int $codeId = null): int
    {
        return LoyaltyReferral::query()
            ->where('referral_programme_id', $programmeId)
            ->where('status', '!=', LoyaltyReferral::DISQUALIFIED)
            ->when($codeId, fn (Builder $query) => $query->where('referral_code_id', $codeId))
            ->count();
    }

    /**
     * Whether contact $contactId of $workspaceId has bought before - an
     * issued invoice, or an online order other than $exceptOrderId not
     * cancelled - or was referred already, by a referral that stands.
     */
    public function knownCustomer(int $workspaceId, int $contactId, ?int $exceptOrderId = null): bool
    {
        return SalesDocument::query()
            ->where('workspace_id', $workspaceId)
            ->where('contact_id', $contactId)
            ->where('type', DocumentType::Invoice->value)
            ->where('status', SalesDocumentStatus::Issued->value)
            ->exists()
            || EcommerceOrder::query()
                ->where('workspace_id', $workspaceId)
                ->where('contact_id', $contactId)
                ->where('status', '!=', EcommerceOrder::CANCELLED)
                ->when($exceptOrderId, fn (Builder $query) => $query->whereKeyNot($exceptOrderId))
                ->exists()
            || LoyaltyReferral::query()
                ->where('workspace_id', $workspaceId)
                ->where('referred_contact_id', $contactId)
                ->where('status', '!=', LoyaltyReferral::DISQUALIFIED)
                ->exists();
    }
}
