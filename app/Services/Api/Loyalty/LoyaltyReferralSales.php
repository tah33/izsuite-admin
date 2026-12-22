<?php

namespace App\Services\Api\Loyalty;

use App\Enums\SalesDocumentStatus;
use App\Models\User\Contact;
use App\Models\User\EcommerceOrder;
use App\Models\User\LoyaltyReferral;
use App\Models\User\SalesDocument;
use App\Models\User\Workspace;
use App\Repositories\User\LoyaltyReferralRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Doc 21 Phase H3a: the referrals sales carry (21.28, 21.33) - a new
 * customer's first online order given a referrer's code: recorded with it,
 * pending, when the code is taken - else the order goes on without, a
 * referral never changing what it costs - and linked to its invoice as that
 * is issued. Phase H3c: it follows its sale - the day it is paid in full,
 * from which its programme's days to wait run; ruled out as its invoice is
 * voided or its order cancelled - and is then settled
 * (LoyaltyReferralSettlement).
 */
class LoyaltyReferralSales
{
    public function __construct(
        protected LoyaltyReferralChecks $checks,
        protected LoyaltyReferralRepository $referrals,
        protected LoyaltyReferralSettlement $settlement,
        protected BusinessCalendar $calendar,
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

    /** Online order $order's referral linked to its invoice $invoice, as that is issued, and following it - inside the transaction issuing it. */
    public function invoiced(EcommerceOrder $order, SalesDocument $invoice): void
    {
        $referral = $this->referrals->forOrder($order);

        if ($referral !== null && $referral->sales_document_id === null) {
            $this->referrals->update($referral, ['sales_document_id' => $invoice->id]);
            $this->follow($invoice);
        }
    }

    /**
     * Phase H3c: invoice $invoice changed - paid, credited, a payment reversed,
     * voided - inside the transaction changing it: its referral, not settled
     * yet, keeps the day it was paid in full, while it is - and is ruled out
     * once it is voided. With no days to wait, it is settled as soon as the
     * payment is saved; the scheduler settles it otherwise.
     */
    public function follow(SalesDocument $invoice): void
    {
        $referral = $this->referrals->openOn($invoice);

        if ($referral === null) {
            return;
        }

        if ($invoice->status === SalesDocumentStatus::Void) {
            $this->settlement->ruleOut($referral, 'Its invoice was voided.', LoyaltyReferral::SOURCE_API);

            return;
        }

        // Nothing more owed: paid, or credited and paid back - which it is looked at for once it is due.
        $settled = in_array($invoice->payment_status, ['paid', 'refunded'], true);

        if ($settled === ($referral->paid_on !== null)) {
            return;
        }

        $this->referrals->update($referral, ['paid_on' => $settled ? $this->paidOn($invoice) : null]);

        if ($settled && $referral->programme->waiting_days === 0) {
            DB::afterCommit(fn () => $this->settleNow($referral->id));
        }
    }

    /** Phase H3c: online order $order cancelled - inside the transaction cancelling it: the referral it carries, not settled yet, ruled out. */
    public function cancelled(EcommerceOrder $order): void
    {
        $referral = $this->referrals->openOf($order);

        if ($referral !== null) {
            $this->settlement->ruleOut($referral, 'Its order was cancelled.', LoyaltyReferral::SOURCE_API);
        }
    }

    /** The day $invoice was paid in full: its last payment's - never after today, in its business - or, settled some other way, today. */
    private function paidOn(SalesDocument $invoice): string
    {
        $today = $this->calendar->today($invoice->workspace)->toDateString();
        $last  = $this->referrals->lastPaymentDay($invoice);

        return $last === null || $last > $today ? $today : $last;
    }

    /** Referral $id settled now - the payment it follows saved already, whatever comes of it. */
    private function settleNow(int $id): void
    {
        try {
            $this->settlement->settle($id);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
