<?php

namespace App\Services\Api\Loyalty;

use App\Models\User\Contact;
use App\Models\User\EcommerceOrder;
use App\Models\User\LoyaltyReferral;
use App\Models\User\SalesDocument;
use App\Models\User\Workspace;
use App\Repositories\User\LoyaltyReferralRepository;
use App\Services\Shared\ActivityLogService;

/**
 * Doc 21 Phase H3a: the referrals sales carry (21.28, 21.33) - a new
 * customer's first online order given a referrer's code: recorded with it,
 * pending, when the code is taken - else the order goes on without, a
 * referral never changing what it costs - and linked to its invoice as that
 * is issued. Phase H3c qualifies and rewards them.
 */
class LoyaltyReferralSales
{
    public function __construct(
        protected LoyaltyReferralChecks $checks,
        protected LoyaltyReferralRepository $referrals,
    ) {}

    /**
     * Online order $order, just placed at $workspace on $today by $contact
     * - who gave $identity's e-mail and phone - with code $given: its
     * referral, from address $ip, inside the transaction placing it.
     */
    public function placed(Workspace $workspace, EcommerceOrder $order, Contact $contact, ?string $given, array $identity, string $today, ?string $ip): ?LoyaltyReferral
    {
        $checked = $this->checks->check($workspace, $today, $given, $contact, $identity, $order->id, true);

        if ($checked === null || $checked['problem'] !== null) {
            return null;
        }

        $referrer = $checked['referral_code']->contact;
        $referral = $this->referrals->create([
            'workspace_id'          => $workspace->id,
            'referral_programme_id' => $checked['programme']->id,
            'referral_code_id'      => $checked['referral_code']->id,
            'code'                  => $checked['code'],
            'referrer_contact_id'   => $referrer?->id,
            'referred_contact_id'   => $contact->id,
            'channel'               => 'store',
            'ecommerce_order_id'    => $order->id,
            'status'                => LoyaltyReferral::PENDING,
            'ip_address'            => $ip,
        ]);

        ActivityLogService::recordCustomer($workspace, 'created', "Referral {$checked['code']} recorded on online order {$order->number}: {$contact->name}, referred by ".($referrer?->name ?? 'a former customer'), $referral);

        return $referral;
    }

    /** Online order $order's referral linked to its invoice $invoice, as that is issued - inside the transaction issuing it. */
    public function invoiced(EcommerceOrder $order, SalesDocument $invoice): void
    {
        $referral = $this->referrals->forOrder($order);

        if ($referral !== null && $referral->sales_document_id === null) {
            $this->referrals->update($referral, ['sales_document_id' => $invoice->id]);
        }
    }
}
