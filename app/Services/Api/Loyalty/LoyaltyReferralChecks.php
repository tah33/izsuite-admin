<?php

namespace App\Services\Api\Loyalty;

use App\Models\User\Contact;
use App\Models\User\EcommerceOrder;
use App\Models\User\SalesDocument;
use App\Models\User\Workspace;
use App\Repositories\User\LoyaltyReferralCodeRepository;
use App\Repositories\User\LoyaltyReferralProgrammeRepository;
use App\Repositories\User\LoyaltyReferralRepository;
use App\Services\Api\Contacts\ContactDuplicates;
use App\Services\Shared\Features;
use App\Services\User\Apps\WorkspaceApps;
use App\Support\FeatureCatalog;
use Illuminate\Support\Str;

/**
 * Doc 21 Phase H3a: a referral code a customer gives, checked (21.28) - taken
 * while Loyalty is on and a programme takes referrals; a code of the
 * business's, not blocked; not the customer's own - their contact's, or
 * one whose e-mail or phone they share - for a new customer alone, one who
 * has not bought, nor been referred, before; within the programme's limits,
 * counting the referrals that stand. Whether the customer is a new one, or
 * the referrer themself, is left for when they are known: their contact.
 * Phase H3e: or a code staff take, on an invoice or at the till - said to
 * them, and asking for the customer first.
 */
class LoyaltyReferralChecks
{
    public function __construct(
        protected LoyaltyReferralProgrammeRepository $programmes,
        protected LoyaltyReferralCodeRepository $codes,
        protected LoyaltyReferralRepository $referrals,
        protected ContactDuplicates $duplicates,
    ) {}

    /**
     * Code $given at $workspace on $today, from $customer when known - and
     * $identity, the e-mail and phone they gave - none for no code. The sale
     * being made, $sale, is not counted as their buying before; with $lock
     * its programme is locked until the transaction ends, so the referrals
     * counted against its limits are those there are. Why it is not taken is
     * said to the customer, in their language, or to $staff.
     *
     * @param  array{email?: ?string, phone?: ?string}  $identity
     * @return array{code: string, programme: ?\App\Models\User\LoyaltyReferralProgramme, referral_code: ?\App\Models\User\LoyaltyReferralCode, problem: ?string}|null
     */
    public function check(Workspace $workspace, string $today, ?string $given, ?Contact $customer, array $identity = [], EcommerceOrder|SalesDocument|null $sale = null, bool $lock = false, bool $staff = false): ?array
    {
        $code = Str::upper(trim((string) $given));

        if ($code === '') {
            return null;
        }

        $refused   = fn (string $problem) => ['code' => $code, 'programme' => null, 'referral_code' => null, 'problem' => $problem];
        $on        = WorkspaceApps::for($workspace)->has('loyalty');
        $open      = Features::enabled(FeatureCatalog::REFERRALS, $workspace);
        $programme = $on && $open ? $this->programmes->taking((int) $workspace->id, $today, $lock) : null;

        if ($programme === null) {
            return $refused(match (true) {
                ! $staff || ($on && ! $open) => __('Referral codes are not being taken just now.'),
                ! $on                        => 'Referral codes need the Loyalty app: turn it on in the Apps Center first.',
                default                      => 'No referral programme takes codes on this date.',
            });
        }

        $referralCode = $this->codes->findByCode((int) $workspace->id, $code);

        $problem = match (true) {
            $referralCode === null                                                    => __('There is no referral code :code: check it, or leave it out.', ['code' => $code]),
            $referralCode->isBlocked()                                                => __('Referral code :code is no longer taken.', ['code' => $code]),
            $staff && $customer === null                                              => 'Choose the customer first: a referral code is for a new one.',
            $this->own($referralCode->contact, $customer, $identity)                  => $staff
                ? "This is {$referralCode->contact->name}'s own referral code: it is for the friends they refer."
                : __('This is your own referral code: it is for the friends you refer.'),
            $customer !== null && $this->referrals->knownCustomer((int) $workspace->id, $customer->id, $sale) => $staff
                ? "Referral codes are for new customers: {$customer->name} has bought from you before."
                : __('Referral codes are for new customers: you have shopped with us before.'),
            $programme->total_limit !== null && $this->referrals->standing($programme->id) >= $programme->total_limit => __('This referral programme has taken all the referrals it takes.'),
            $programme->per_referrer_limit !== null && $this->referrals->standing($programme->id, $referralCode->id) >= $programme->per_referrer_limit => __('Referral code :code has been used as often as it may be.', ['code' => $code]),
            default                                                                   => null,
        };

        return $problem === null
            ? ['code' => $code, 'programme' => $programme, 'referral_code' => $referralCode, 'problem' => null]
            : $refused($problem);
    }

    /** Whether $referrer is the customer: their contact, or one sharing an e-mail or phone with them. */
    private function own(?Contact $referrer, ?Contact $customer, array $identity): bool
    {
        if ($referrer === null) {
            return false;
        }

        if ($customer !== null && $customer->id === $referrer->id) {
            return true;
        }

        $theirs = $this->keys([$referrer->email], [$referrer->phone, $referrer->alt_phone]);
        $given  = $this->keys([$identity['email'] ?? null, $customer?->email], [$identity['phone'] ?? null, $customer?->phone, $customer?->alt_phone]);

        return array_intersect($theirs, $given) !== [];
    }

    /** The e-mail and phone keys of $emails and $phones, tidied as duplicates are compared. */
    private function keys(array $emails, array $phones): array
    {
        $keys = [];

        foreach (array_filter($emails) as $email) {
            $keys = [...$keys, ...$this->duplicates->keys(['email' => $email])];
        }

        foreach (array_filter($phones) as $phone) {
            $keys = [...$keys, ...$this->duplicates->keys(['phone' => $phone])];
        }

        return array_values(array_unique($keys));
    }
}
