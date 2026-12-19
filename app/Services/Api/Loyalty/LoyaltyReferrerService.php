<?php

namespace App\Services\Api\Loyalty;

use App\Models\User\LoyaltyReferralCode;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\ContactRepository;
use App\Repositories\User\LoyaltyReferralCodeRepository;
use App\Repositories\User\LoyaltyReferralRepository;
use App\Repositories\User\StorefrontRepository;
use App\Services\Shared\ActivityLogService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Doc 21 Phase H3a: referrers and their referrals (21.28) - the codes listed
 * and seen with View Loyalty, each with its links at the business's live
 * stores; one made for a customer, blocked and unblocked under Manage
 * Referrals. A blocked referrer refers no one more; the referrals they made
 * are kept. The referrals listed with View Loyalty.
 */
class LoyaltyReferrerService
{
    public function __construct(
        protected LoyaltyReferralCodeRepository $codes,
        protected LoyaltyReferralRepository $referrals,
        protected ContactRepository $contacts,
        protected StorefrontRepository $storefronts,
        protected LoyaltyReferralCodes $maker,
    ) {}

    public function list(Workspace $workspace, array $filters): LengthAwarePaginator
    {
        return $this->codes->list($workspace, $filters, (int) ($filters['page'] ?? 1));
    }

    /** Referrer $id, with their code's link at each of the business's live stores. */
    public function find(Workspace $workspace, int $id): LoyaltyReferralCode
    {
        $code = $this->codes->findFor($workspace, $id) ?? abort(404, 'Referrer not found.');
        $code->links = $this->storefronts->liveFor($workspace)
            ->map(fn ($storefront) => ['store' => $storefront->name, 'link' => LoyaltyReferralCodes::linkOf($storefront, $code->code)])
            ->values()
            ->all();

        return $code;
    }

    /** A code made for customer $contactId - one each. */
    public function create(Workspace $workspace, User $user, int $contactId): LoyaltyReferralCode
    {
        $contact = $this->contacts->findFor($workspace, $contactId);

        if ($contact === null || ! $contact->isCustomer()) {
            throw ValidationException::withMessages(['contact_id' => 'Choose one of your customers.']);
        }

        if ($existing = $this->codes->forContact((int) $workspace->id, $contact->id)) {
            throw ValidationException::withMessages(['contact_id' => "{$contact->name} has a referral code already: {$existing->code}."]);
        }

        return DB::transaction(function () use ($workspace, $user, $contact) {
            $code = $this->maker->make($contact, LoyaltyReferralCode::SOURCE_API, $user->id);

            ActivityLogService::record('created', "Made referral code {$code->code} for {$contact->name}", $code, ['source' => 'api']);

            return $this->find($workspace, $code->id);
        });
    }

    /** Referrer $id blocked, for $reason: they refer no one more. */
    public function block(Workspace $workspace, User $user, int $id, string $reason): LoyaltyReferralCode
    {
        $code = $this->find($workspace, $id);

        if ($code->isBlocked()) {
            throw ValidationException::withMessages(['status' => 'It is blocked already.']);
        }

        return $this->change($workspace, $code, ['blocked_at' => now(), 'blocked_reason' => trim($reason), 'blocked_by' => $user->id], "Blocked referral code {$code->code} of {$code->contact?->name}: ".trim($reason));
    }

    /** Referrer $id unblocked: they refer customers again. */
    public function unblock(Workspace $workspace, User $user, int $id): LoyaltyReferralCode
    {
        $code = $this->find($workspace, $id);

        if (! $code->isBlocked()) {
            throw ValidationException::withMessages(['status' => 'It is not blocked.']);
        }

        return $this->change($workspace, $code, ['blocked_at' => null, 'blocked_reason' => null, 'blocked_by' => null], "Unblocked referral code {$code->code} of {$code->contact?->name}");
    }

    /** A page of the business's referrals. */
    public function referrals(Workspace $workspace, array $filters): LengthAwarePaginator
    {
        return $this->referrals->list($workspace, $filters, (int) ($filters['page'] ?? 1));
    }

    private function change(Workspace $workspace, LoyaltyReferralCode $code, array $fields, string $what): LoyaltyReferralCode
    {
        return DB::transaction(function () use ($workspace, $code, $fields, $what) {
            if ($this->codes->locked($code)?->blocked_at?->toIso8601String() !== $code->blocked_at?->toIso8601String()) {
                throw ValidationException::withMessages(['status' => 'It changed meanwhile: look at it again.']);
            }

            $this->codes->update($code, $fields);

            ActivityLogService::record('updated', $what, $code, ['source' => 'api']);

            return $this->find($workspace, $code->id);
        });
    }
}
