<?php

namespace App\Services\Api\Loyalty;

use App\Models\User\Contact;
use App\Models\User\LoyaltyReferralCode;
use App\Models\User\Storefront;
use App\Repositories\User\LoyaltyReferralCodeRepository;
use App\Services\Api\Ecommerce\StorefrontAddress;
use Illuminate\Support\Str;

/**
 * Doc 21 Phase H3a: a referrer's own code (21.28) - the letters of their first
 * name, up to eight - written in plain ones when it is in others, REF when it
 * has none - a dash and four letters and digits none easily mistaken:
 * "KARIM-7Q4M". One across the business's referrers, kept
 * in capitals. Its link is the store's address with ?ref= and the code.
 */
class LoyaltyReferralCodes
{
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private const NAME_LETTERS = 8;

    public function __construct(
        protected LoyaltyReferralCodeRepository $codes,
        protected StorefrontAddress $address,
    ) {}

    /** $contact's code, made now by $source - its user's, when the business makes it. */
    public function make(Contact $contact, string $source, ?int $userId): LoyaltyReferralCode
    {
        return $this->codes->create([
            'workspace_id' => $contact->workspace_id,
            'contact_id'   => $contact->id,
            'code'         => $this->code((int) $contact->workspace_id, (string) $contact->name),
            'source'       => $source,
            'created_by'   => $userId,
        ]);
    }

    /** $code's link at $storefront: "https://izsuite.com/store/rahman-online?ref=KARIM-7Q4M". */
    public function linkOf(Storefront $storefront, string $code): string
    {
        return $this->address->to($storefront, '?ref='.rawurlencode($code));
    }

    /** A code no other referrer of $workspaceId has, from $name. */
    private function code(int $workspaceId, string $name): string
    {
        $first = preg_replace('/[^A-Z]/', '', Str::upper(Str::ascii(Str::before(trim($name), ' '))));
        $stem  = $first === '' ? 'REF' : substr($first, 0, self::NAME_LETTERS);

        do {
            $code = $stem.'-';

            for ($at = 0; $at < 4; $at++) {
                $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
        } while ($this->codes->codeTaken($workspaceId, $code));

        return $code;
    }
}
