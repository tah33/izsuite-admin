<?php

namespace App\Services\Api\Loyalty;

use App\Models\User\LoyaltyReferral;
use App\Repositories\User\LoyaltyReferralRepository;

/**
 * Doc 21 Phase H3c: what makes a referral look like one customer referring
 * themself, or the same one referred again and again (21.28, 21.33) - its
 * order from an address another friend of the referrer's ordered from in the
 * last days, or the referrer themself did; or an e-mail that is another form
 * of the referrer's or of another friend's: what follows a "+", and the dots
 * in a Gmail address, change nothing of where it arrives. A family shares an
 * address, so the referral is held for the business to look at, not refused.
 */
class LoyaltyReferralFlags
{
    /** How many days back referrals from one address count as repeated. */
    public const DAYS = 30;

    private const GMAIL = ['gmail.com', 'googlemail.com'];

    public function __construct(
        protected LoyaltyReferralRepository $referrals,
    ) {}

    /** @return list<string> why $referral is to be looked at, in words - none when nothing is */
    public function of(LoyaltyReferral $referral): array
    {
        $referrer = $referral->referrer?->name ?? 'the referrer';
        $others   = $this->referrals->othersOf($referral);
        $flags    = [];

        if (filled($referral->ip_address)) {
            $since = $referral->created_at->copy()->subDays(self::DAYS);
            $same  = $others->first(fn (LoyaltyReferral $other) => $other->ip_address === $referral->ip_address && $other->created_at >= $since);

            if ($same) {
                $flags[] = "It was ordered from the same address as another friend of {$referrer}'s, ".($same->referred?->name ?? 'a former customer').'.';
            }

            if ($this->referrals->referrerOrderedFrom($referral)) {
                $flags[] = "It was ordered from an address {$referrer} orders from.";
            }
        }

        $email = $this->plain($referral->referred?->email);

        if ($email !== null && $email === $this->plain($referral->referrer?->email)) {
            $flags[] = "Its customer's e-mail is another form of {$referrer}'s.";
        } elseif ($email !== null && ($same = $others->first(fn (LoyaltyReferral $other) => $this->plain($other->referred?->email) === $email))) {
            $flags[] = "Its customer's e-mail is another form of that of {$same->referred->name}, whom {$referrer} referred too.";
        }

        return $flags;
    }

    /** Where $email arrives: in small letters, without what follows a "+", nor a Gmail address's dots. */
    private function plain(?string $email): ?string
    {
        $email = mb_strtolower(trim((string) $email));

        if (! str_contains($email, '@')) {
            return null;
        }

        $at     = strrpos($email, '@');
        $domain = substr($email, $at + 1);
        $name   = explode('+', substr($email, 0, $at), 2)[0];

        return in_array($domain, self::GMAIL, true) ? str_replace('.', '', $name).'@gmail.com' : "{$name}@{$domain}";
    }
}
