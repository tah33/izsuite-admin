<?php

namespace App\Services\Api\Ecommerce;

use App\Models\User\LoyaltyCoupon;
use App\Models\User\LoyaltyReferralCode;
use App\Models\User\LoyaltyReferralProgramme;
use App\Models\User\Storefront;
use App\Models\User\StorefrontCustomer;
use App\Models\User\Workspace;
use App\Repositories\User\LoyaltyReferralCodeRepository;
use App\Repositories\User\LoyaltyReferralProgrammeRepository;
use App\Repositories\User\LoyaltyReferralRepository;
use App\Services\Api\Loyalty\LoyaltyCouponIssue;
use App\Services\Api\Loyalty\LoyaltyReferralChecks;
use App\Services\Api\Loyalty\LoyaltyReferralCodes;
use App\Services\Api\Loyalty\LoyaltyReferralRewards;
use App\Services\Documents\DocumentFormat;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\Features;
use App\Services\User\Apps\WorkspaceApps;
use App\Support\FeatureCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Doc 21 Phase H3a: referrals at the online store (21.28) - a signed-in
 * customer's own code and its link, made by them in their account while a
 * programme takes referrals and their e-mail is verified, with what it
 * gives them and the friends they refer; and a code given at checkout,
 * checked as the order is reviewed - whether its customer is a new one, or
 * the referrer themself, once they are known: signed in, or the order placed.
 * From Phase H3b, whether checkout offers the code's field, and whether the
 * account leads to the referral page; from Phase H3c, the codes their
 * referrals gave them.
 */
class StorefrontReferrals
{
    public function __construct(
        protected LoyaltyReferralChecks $checks,
        protected LoyaltyReferralProgrammeRepository $programmes,
        protected LoyaltyReferralCodeRepository $codes,
        protected LoyaltyReferralRepository $referrals,
        protected LoyaltyReferralCodes $maker,
        protected LoyaltyReferralRewards $rewards,
        protected BusinessCalendar $calendar,
    ) {}

    /**
     * $storefront's checkout on $today, by $account when signed in: whether it
     * offers a referral code's field (Phase H3b) - while a programme takes
     * referrals, and not to a customer known to have bought before - and code
     * $given there, if one is: what it gives them, how many days after the
     * order is paid, and the least it comes to before tax, in the business's
     * currency - or why it is not taken.
     *
     * @return array{offered: bool, given: ?array{code: string, gives: ?string, waiting_days: ?int, minimum: ?string, currency: string, problem: ?string}}
     */
    public function review(Storefront $storefront, string $today, ?string $given, ?StorefrontCustomer $account): array
    {
        $workspace = $storefront->workspace;
        $customer  = $account?->isVerified() && $account->contact_id ? $account->contact : null;
        $checked   = $this->checks->check($workspace, $today, $given, $customer);

        return [
            'offered' => $this->taking($storefront) !== null && ($customer === null || ! $this->referrals->knownCustomer((int) $workspace->id, $customer->id)),
            'given'   => $checked === null ? null : [
                'code'         => $checked['code'],
                'gives'        => $checked['programme'] ? $this->rewards->words($workspace, $checked['programme'], 'referred') : null,
                'waiting_days' => $checked['programme']?->waiting_days,
                'minimum'      => $checked['programme']?->minimum_purchase,
                'currency'     => (string) $workspace->base_currency,
                'problem'      => $checked['problem'],
            ],
        ];
    }

    /** Whether $account leads to its referral page (Phase H3b): while a programme takes referrals, or once they have a code. */
    public function shownTo(StorefrontCustomer $account): bool
    {
        return $this->taking($account->storefront) !== null
            || ($account->contact_id !== null && $this->codes->forContact((int) $account->storefront->workspace_id, (int) $account->contact_id) !== null);
    }

    /**
     * What $account's referral page shows: the programme taking referrals -
     * none while none is - what it gives them and the friends they refer,
     * its least purchase and days to wait; their code and link, if they have
     * one, blocked or not, and the friends they referred that stand, and
     * those rewarded; and the codes referrals gave them (Phase H3c), as the
     * referrer or as the friend.
     *
     * @return array{programme: ?array, code: ?string, link: ?string, blocked: bool, referred: int, rewarded: int, can_make: bool, rewards: list<array{code: string, gives: string, minimum: ?string, until: ?string, state: string}>}
     */
    public function account(StorefrontCustomer $account): array
    {
        $storefront = $account->storefront;
        $workspace  = $storefront->workspace;
        $programme  = $this->taking($storefront);
        $code       = $account->contact_id ? $this->codes->forContact((int) $workspace->id, (int) $account->contact_id) : null;

        return [
            'programme' => $programme === null ? null : [
                'name'         => $programme->name,
                'you_get'      => $this->rewards->words($workspace, $programme, 'referrer'),
                'they_get'     => $this->rewards->words($workspace, $programme, 'referred'),
                'minimum'      => $programme->minimum_purchase,
                'currency'     => (string) $workspace->base_currency,
                'waiting_days' => $programme->waiting_days,
                'ends_on'      => $programme->ends_on?->toDateString(),
            ],
            'code'      => $code?->code,
            'link'      => $code && ! $code->isBlocked() ? $this->maker->linkOf($storefront, $code->code) : null,
            'blocked'   => (bool) $code?->isBlocked(),
            'referred'  => (int) ($code->referrals_count ?? 0),
            'rewarded'  => (int) ($code->rewarded_count ?? 0),
            'can_make'  => $code === null && $programme !== null && $account->isVerified() && $account->contact_id !== null,
            'rewards'   => $account->isVerified() && $account->contact_id !== null ? $this->given($workspace, (int) $account->contact_id) : [],
        ];
    }

    /** $account's own code made, if it has none: while a programme takes referrals and their e-mail is verified. */
    public function make(StorefrontCustomer $account): array
    {
        if (! $account->isVerified() || $account->contact_id === null) {
            throw ValidationException::withMessages(['code' => 'Verify your e-mail address first: your code is made once it is.']);
        }

        $storefront = $account->storefront;

        if ($this->taking($storefront) === null) {
            throw ValidationException::withMessages(['code' => 'Referral codes are not being given just now.']);
        }

        DB::transaction(function () use ($account, $storefront) {
            if ($this->codes->forContact((int) $storefront->workspace_id, (int) $account->contact_id) !== null) {
                return;
            }

            $code = $this->maker->make($account->contact, LoyaltyReferralCode::SOURCE_STOREFRONT, null);

            ActivityLogService::recordCustomer($storefront->workspace, 'created', "Referral code {$code->code} made by {$account->contact->name} in their account at {$storefront->name}", $code);
        });

        return $this->account($account);
    }

    /**
     * Phase H3c: the codes referrals gave contact $contactId, the latest
     * first: what each takes off, the least order it is for in the business's
     * currency, its last day, and whether it is ready to use, used or expired.
     *
     * @return list<array{code: string, gives: string, minimum: ?string, currency: string, until: ?string, state: string}>
     */
    private function given(Workspace $workspace, int $contactId): array
    {
        $today    = $this->calendar->today($workspace)->toDateString();
        $currency = (string) $workspace->base_currency;
        $format   = new DocumentFormat($workspace->date_format ?? 'd M Y', $workspace->number_format ?? 'comma_dot');

        return $this->referrals->codesGivenTo((int) $workspace->id, $contactId)->map(fn (LoyaltyCoupon $code) => [
            'code'     => $code->code,
            'gives'    => LoyaltyCouponIssue::offer($code, $format, $currency),
            'minimum'  => $code->minimum,
            'currency' => $currency,
            'until'    => $code->ends_on?->toDateString(),
            'state'    => match (true) {
                (bool) $code->used                              => 'used',
                $code->stateOn($today) === LoyaltyCoupon::ACTIVE => 'ready',
                default                                         => 'expired',
            },
        ])->all();
    }

    /** The programme taking referrals at $storefront's business today, while Loyalty is on. */
    private function taking(Storefront $storefront): ?LoyaltyReferralProgramme
    {
        $workspace = $storefront->workspace;

        return WorkspaceApps::for($workspace)->has('loyalty') && Features::enabled(FeatureCatalog::REFERRALS, $workspace)
            ? $this->programmes->taking((int) $workspace->id, $this->calendar->today($workspace)->toDateString())
            : null;
    }
}
