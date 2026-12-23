<?php

namespace App\Services\Api\Loyalty;

use App\Models\User\Contact;
use App\Models\User\SalesDocument;
use App\Models\User\Workspace;
use App\Repositories\User\ContactRepository;
use App\Repositories\User\LoyaltyReferralProgrammeRepository;
use App\Repositories\User\LoyaltyReferralRepository;
use App\Services\Shared\Features;
use App\Services\User\Apps\WorkspaceApps;
use App\Support\FeatureCatalog;
use Illuminate\Validation\ValidationException;

/**
 * Doc 21 Phase H3e: a referral code staff take (21.28) - on a Sales invoice,
 * or at the Point of Sale - from a new customer a friend sent. As it is
 * typed they are told whose it is and what it gives the customer, or why it
 * is not taken. A draft invoice keeps it, counting against no limit: its
 * referral is recorded as the sale is made - the invoice issued - the code
 * checked again then, its programme locked. It never changes what the sale
 * comes to.
 */
class LoyaltyReferralIntake
{
    public const SALES = 'sales';

    public const POS = 'pos';

    public function __construct(
        protected LoyaltyReferralChecks $checks,
        protected LoyaltyReferralProgrammeRepository $programmes,
        protected LoyaltyReferralRepository $referrals,
        protected LoyaltyReferralRewards $rewards,
        protected LoyaltyReferralSales $sales,
        protected ContactRepository $contacts,
    ) {}

    /**
     * Code $given on a sale of $day to contact $contactId - none while no one
     * is chosen, or for the walk-in customer: whether its field is offered -
     * while a programme takes referrals, to a new customer - and whose it is,
     * what it gives the customer, how many days after the sale is paid, and
     * the least its items come to, in the business's currency - or why it is
     * not taken.
     *
     * @return array{referral_offered: bool, referral: ?array{code: string, referrer: ?string, gives: ?string, waiting_days: int, minimum: ?string, currency: string}, referral_refused: ?string}
     */
    public function review(Workspace $workspace, string $day, ?string $given, ?int $contactId): array
    {
        $customer = $this->customer($workspace, $contactId);
        $checked  = $this->checks->check($workspace, $day, $given, $customer, staff: true);

        return [
            'referral_offered' => $customer !== null && $this->taking($workspace, $day) && ! $this->referrals->knownCustomer((int) $workspace->id, $customer->id),
            'referral'         => $checked === null || $checked['problem'] !== null ? null : [
                'code'         => $checked['code'],
                'referrer'     => $checked['referral_code']->contact?->name,
                'gives'        => $this->rewards->words($workspace, $checked['programme'], 'referred'),
                'waiting_days' => (int) $checked['programme']->waiting_days,
                'minimum'      => $checked['programme']->minimum_purchase,
                'currency'     => (string) $workspace->base_currency,
            ],
            'referral_refused' => $checked['problem'] ?? null,
        ];
    }

    /**
     * Code $given on a sale of $day to contact $contactId, as the sale keeps
     * it: in capitals, none for none - refused at its field when it is not
     * taken, or when the invoice is a $deposit: paid towards a purchase, it is
     * none yet.
     */
    public function kept(Workspace $workspace, string $day, ?string $given, ?int $contactId, bool $deposit = false): ?string
    {
        $checked = $this->checks->check($workspace, $day, $given, $this->customer($workspace, $contactId), staff: true);

        if ($checked !== null && ($problem = $deposit ? 'A deposit invoice takes no referral code: give it on the invoice of what is sold.' : $checked['problem'])) {
            throw ValidationException::withMessages(['referral_code' => $problem]);
        }

        return $checked['code'] ?? null;
    }

    /**
     * The referral of $invoice, a sale made in $channel to contact $contactId
     * with code $given, recorded inside the transaction making it: the code
     * checked again, its programme locked, so its limits hold.
     */
    public function sold(Workspace $workspace, SalesDocument $invoice, ?string $given, string $channel, ?int $contactId): void
    {
        $customer = $this->customer($workspace, $contactId);
        $checked  = $this->checks->check($workspace, substr((string) $invoice->document_date, 0, 10), $given, $customer, sale: $invoice, lock: true, staff: true);

        if ($checked === null) {
            return;
        }

        if ($checked['problem'] !== null) {
            $without = $channel === self::POS ? 'the sale to complete it' : 'the invoice to issue it';

            throw ValidationException::withMessages(['referral_code' => "Referral code {$checked['code']} cannot be taken now: ".lcfirst($checked['problem'])." Take it off {$without}."]);
        }

        $this->sales->sold($workspace, $invoice, $customer, $checked, $channel);
    }

    private function customer(Workspace $workspace, ?int $contactId): ?Contact
    {
        return $contactId ? $this->contacts->findFor($workspace, $contactId) : null;
    }

    /** Whether a programme takes referrals on $day, while Loyalty is on. */
    private function taking(Workspace $workspace, string $day): bool
    {
        return WorkspaceApps::for($workspace)->has('loyalty') && Features::enabled(FeatureCatalog::REFERRALS, $workspace)
            && $this->programmes->taking((int) $workspace->id, $day) !== null;
    }
}
