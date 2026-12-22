<?php

namespace App\Repositories\User;

use App\Enums\DocumentType;
use App\Enums\SalesDocumentStatus;
use App\Models\User\EcommerceOrder;
use App\Models\User\LoyaltyCoupon;
use App\Models\User\LoyaltyReferral;
use App\Models\User\LoyaltyReferralProgramme;
use App\Models\User\SalesDocument;
use App\Models\User\SalesPayment;
use App\Models\User\Workspace;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Doc 21 Phase H3a: the queries on referrals - and on whether a customer is a new one. Phase H3c: those that settle them. */
class LoyaltyReferralRepository
{
    public const PER_PAGE = 25;

    /** The most codes a customer's referral page lists. */
    private const CODES = 20;

    /** A referral's programme with what it gives each side: a coupon's terms with what they are for, or a loyalty programme with who it is for. */
    private const REWARDS = ['programme.referrerCoupon.items', 'programme.referredCoupon.items', 'programme.referrerProgramme.groups', 'programme.referredProgramme.groups'];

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
            ->with(['programme:id,name,waiting_days', 'referrer:id,name', 'referred:id,name', 'order:id,number', 'invoice:id,number'])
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

    /** Phase H3c: $workspace's referral $id as its record shows it: its programme with its rewards, both customers, its sale, who reviewed it and what each side was given. */
    public function findFor(Workspace $workspace, int $id): ?LoyaltyReferral
    {
        $referral = LoyaltyReferral::query()
            ->where('workspace_id', $workspace->id)
            ->with([...self::REWARDS, 'referrer', 'referred', 'order:id,number', 'invoice:id,number', 'reviewer:id,first_name,last_name'])
            ->find($id);

        return $referral === null ? null : $this->withGiven($referral);
    }

    /** Phase H3c: $referral with what each side was given: its code, and whether it is used, or its points and their membership. */
    public function withGiven(LoyaltyReferral $referral): LoyaltyReferral
    {
        foreach (LoyaltyReferralProgramme::SIDES as $side) {
            $referral->load([
                "{$side}Coupon" => fn ($query) => $query->withExists(['redemptions as used' => fn (Builder $query) => LoyaltyCouponRepository::used($query)]),
                "{$side}Entry.membership.programme:id,name,points_name",
            ]);
        }

        return $referral;
    }

    /** Phase H3c: referral $id with all that settling it reads - its programme with its business and rewards, its code, both customers and its invoice - held until the transaction ends. */
    public function lockedWithSale(int $id): ?LoyaltyReferral
    {
        return LoyaltyReferral::query()
            ->lockForUpdate()
            ->with(['programme.workspace', ...self::REWARDS, 'referralCode', 'referrer', 'referred', 'invoice'])
            ->find($id);
    }

    /** Phase H3c: the referral not settled yet that invoice $invoice carries, if one does, held until the transaction ends. */
    public function openOn(SalesDocument $invoice): ?LoyaltyReferral
    {
        return $this->lockedOpen(LoyaltyReferral::query()->where('sales_document_id', $invoice->id));
    }

    /** Phase H3c: the referral not settled yet that online order $order carries, if one does, held until the transaction ends. */
    public function openOf(EcommerceOrder $order): ?LoyaltyReferral
    {
        return $this->lockedOpen(LoyaltyReferral::query()->where('ecommerce_order_id', $order->id));
    }

    /** Phase H3c: the day of $invoice's last completed payment - none when something else settled it. */
    public function lastPaymentDay(SalesDocument $invoice): ?string
    {
        $day = SalesPayment::query()
            ->where('sales_document_id', $invoice->id)
            ->where('kind', SalesPayment::PAYMENT)
            ->where('status', SalesPayment::COMPLETED)
            ->max('payment_date');

        return $day === null ? null : substr((string) $day, 0, 10);
    }

    /** Phase H3c: the programmes with referrals paid for and not settled yet - paused and ended ones too - with their businesses. */
    public function programmesWaiting(): Collection
    {
        return LoyaltyReferralProgramme::query()
            ->whereIn('id', LoyaltyReferral::query()->where('status', LoyaltyReferral::PENDING)->whereNotNull('paid_on')->select('referral_programme_id'))
            ->with('workspace')
            ->orderBy('id')
            ->get();
    }

    /**
     * Phase H3c: up to $limit of $programme's referrals paid for on $lastDay
     * or before - its days to wait passed - and not settled yet, the first
     * paid first.
     *
     * @return Collection<int, int>
     */
    public function dueUnder(LoyaltyReferralProgramme $programme, string $lastDay, int $limit): Collection
    {
        return LoyaltyReferral::query()
            ->where('referral_programme_id', $programme->id)
            ->where('status', LoyaltyReferral::PENDING)
            ->whereDate('paid_on', '<=', $lastDay)
            ->orderBy('paid_on')
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');
    }

    /** Phase H3c: the other customers $referral's referrer referred - ruled out since or not - the latest first. */
    public function othersOf(LoyaltyReferral $referral): Collection
    {
        if ($referral->referral_code_id === null) {
            return new Collection();
        }

        return LoyaltyReferral::query()
            ->where('referral_code_id', $referral->referral_code_id)
            ->whereKeyNot($referral->id)
            ->where(fn (Builder $query) => $query->whereNull('referred_contact_id')->orWhere('referred_contact_id', '!=', (int) $referral->referred_contact_id))
            ->with('referred:id,name,email')
            ->orderByDesc('id')
            ->get(['id', 'referred_contact_id', 'ip_address', 'created_at']);
    }

    /** Phase H3c: whether $referral's referrer placed an online order of their own from its address. */
    public function referrerOrderedFrom(LoyaltyReferral $referral): bool
    {
        return $referral->referrer_contact_id !== null && EcommerceOrder::query()
            ->where('workspace_id', $referral->workspace_id)
            ->where('contact_id', $referral->referrer_contact_id)
            ->where('ip_address', $referral->ip_address)
            ->exists();
    }

    /** Phase H3c: the codes referrals gave contact $contactId of $workspaceId - for referring a friend, or as one - the latest first, each with whether it is used. */
    public function codesGivenTo(int $workspaceId, int $contactId): Collection
    {
        $given = fn (string $side) => LoyaltyReferral::query()->where('workspace_id', $workspaceId)->whereNotNull("{$side}_coupon_id")->select("{$side}_coupon_id");

        return LoyaltyCoupon::query()
            ->where('workspace_id', $workspaceId)
            ->where('contact_id', $contactId)
            ->where(fn (Builder $query) => $query->whereIn('id', $given('referrer'))->orWhereIn('id', $given('referred')))
            ->withExists(['redemptions as used' => fn (Builder $query) => LoyaltyCouponRepository::used($query)])
            ->orderByDesc('id')
            ->limit(self::CODES)
            ->get();
    }

    /**
     * Doc 21 Phase I3a: how many of $workspace's referrals qualified from
     * $from to $to and were not ruled out since - at $locationIds, by the
     * sale that made each (any, for null), and of customer group $groupId's
     * customers alone, with one.
     */
    public function converted(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, ?array $locationIds, ?int $groupId = null): int
    {
        return LoyaltyReferral::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('status', [LoyaltyReferral::QUALIFIED, LoyaltyReferral::REWARDED])
            ->whereBetween('qualified_at', [$from, $to])
            ->when($locationIds !== null, fn (Builder $query) => $query->whereHas('invoice', fn (Builder $query) => $query->whereIn('location_id', $locationIds)))
            ->when($groupId, fn (Builder $query) => $query->whereIn('referred_contact_id', CustomerGroupRepository::contactsOf($groupId)))
            ->count();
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
     * issued invoice, or an online order not cancelled, other than $sale, the
     * one being made - or was referred already, by a referral that stands. A
     * deposit's invoice is no purchase yet (Phase H3e). What a contact merged
     * into theirs bought, they did (Phase J5b).
     */
    public function knownCustomer(int $workspaceId, int $contactId, EcommerceOrder|SalesDocument|null $sale = null): bool
    {
        $theirs = ContactRepository::withMerged($contactId);

        return SalesDocument::query()
            ->where('workspace_id', $workspaceId)
            ->whereIn('contact_id', $theirs)
            ->where('type', DocumentType::Invoice->value)
            ->where('status', SalesDocumentStatus::Issued->value)
            ->where('is_deposit', false)
            ->when($sale instanceof SalesDocument, fn (Builder $query) => $query->whereKeyNot($sale->id))
            ->exists()
            || EcommerceOrder::query()
                ->where('workspace_id', $workspaceId)
                ->whereIn('contact_id', $theirs)
                ->where('status', '!=', EcommerceOrder::CANCELLED)
                ->when($sale instanceof EcommerceOrder, fn (Builder $query) => $query->whereKeyNot($sale->id))
                ->exists()
            || LoyaltyReferral::query()
                ->where('workspace_id', $workspaceId)
                ->where('referred_contact_id', $contactId)
                ->where('status', '!=', LoyaltyReferral::DISQUALIFIED)
                ->exists();
    }

    /** The one $query finds that is not settled yet - found first, and only then held, so a sale with none holds nothing. */
    private function lockedOpen(Builder $query): ?LoyaltyReferral
    {
        $id = $query->whereIn('status', LoyaltyReferral::OPEN)->value('id');

        return $id === null ? null : LoyaltyReferral::query()->whereIn('status', LoyaltyReferral::OPEN)->with('programme')->lockForUpdate()->find($id);
    }
}
