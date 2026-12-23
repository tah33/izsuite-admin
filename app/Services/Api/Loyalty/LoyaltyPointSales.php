<?php

namespace App\Services\Api\Loyalty;

use App\Enums\SalesDocumentStatus;
use App\Models\User\EcommerceOrder;
use App\Models\User\LoyaltyMembership;
use App\Models\User\LoyaltyPointEntry;
use App\Models\User\LoyaltyProgramme;
use App\Models\User\SalesDocument;
use App\Models\User\Workspace;
use App\Repositories\User\LoyaltyMembershipRepository;
use App\Repositories\User\LoyaltySaleRepository;
use App\Services\Shared\BusinessCalendar;
use App\Services\User\Apps\WorkspaceApps;
use App\Support\Decimal;
use Illuminate\Validation\ValidationException;

/**
 * Doc 21 Phase G3a (21.24, 21.33): loyalty points redeemed on a sale. Its
 * customer's points are taken off what it comes to, at their programme's
 * rate, as a part of its discount, before tax: no fewer than the programme
 * redeems at once, no more than the member has available, nor than the share
 * of the sale the programme lets points pay.
 *
 * The points are the first open membership's whose programme redeems them
 * where the sale is made - active, or paused - while the member is active. A
 * draft holds them, checked again as it is issued: spending them is then a
 * Redeemed entry in the member's ledger, linked to the sale, in the
 * transaction that issues it - a sale not made spends nothing. Voided, the
 * sale gives them back; credited, the share of them its credit notes credit.
 * Given back, they expire as points made available that day do.
 */
class LoyaltyPointSales
{
    private const SCALE = 10;

    /** Doc 21 Phase G3e: take()'s refusals a shopper is told in their own words (StorefrontPoints). */
    public const OFF = 'Points are redeemed through the Loyalty app: turn it on in the Apps Center first.';

    public const NONE = 'This customer has no loyalty membership whose points are redeemed here.';

    public function __construct(
        protected LoyaltySaleRepository $sales,
        protected LoyaltyMembershipRepository $memberships,
        protected LoyaltyLedger $ledger,
        protected BusinessCalendar $calendar,
    ) {}

    /**
     * The $points the sale's customer means to spend, on what it comes to with
     * its own discount and coupon ($rows and $totals, in its currency): what
     * they take off, and whose they are - or why they cannot be. Locked when
     * $lock, as the sale is made.
     *
     * @return array{points: int, amount: string, base: string, membership: LoyaltyMembership}|array{refused: string}|null
     */
    public function take(Workspace $workspace, array $header, array $rows, array $totals, ?int $points, string $family = 'sales', bool $lock = false): ?array
    {
        if (! $points) {
            return null;
        }

        if (! WorkspaceApps::for($workspace)->has('loyalty')) {
            return ['refused' => self::OFF];
        }

        $membership = $this->redeeming($workspace, $header['contact_id'] ?? null, $family, $header['location_id'] ?? null, $lock);

        if (! $membership) {
            return ['refused' => self::NONE];
        }

        $programme = $membership->programme;
        // Doc 21 Phase G3e: at the online store, said to the shopper themself - in their language (Doc 19 section 19.4).
        $store     = $family === 'ecommerce';
        $name      = $programme->points_name ?: __('points');

        if ($programme->redeem_minimum && $points < $programme->redeem_minimum) {
            return ['refused' => __('At least :points :name are redeemed at once.', ['points' => number_format($programme->redeem_minimum), 'name' => $name])];
        }

        if ($points > $membership->available_points) {
            $has = number_format($membership->available_points);

            return ['refused' => $store ? __('You have :points :name available.', ['points' => $has, 'name' => $name]) : "The customer has {$has} {$name} available."];
        }

        $rate   = (string) ($header['exchange_rate'] ?? '1');
        $base   = $this->worth($programme, $points);
        $amount = Decimal::round(bcdiv($base, $rate, self::SCALE));
        $sold   = array_filter($rows, fn (array $row) => empty($row['deposit_invoice_id']));
        $all    = Decimal::sum(array_column($sold, 'amount'));
        // Doc 21 Phase H2j: never on a gift card - what it is sold for is what it is worth: what the sale comes to without them,
        // less their share of its discount.
        $priced = Decimal::sum(array_column(array_filter($sold, fn (array $row) => empty($row['gift_card'])), 'amount'));

        if (Decimal::isZero($priced) && ! Decimal::isZero($all)) {
            return ['refused' => __(':Name do not pay for gift cards.', ['name' => $name])];
        }

        $left   = Decimal::max('0.00', bcsub($priced, Decimal::isZero($all) ? '0.00' : Decimal::round(bcdiv(bcmul((string) $totals['discount_total'], $priced, self::SCALE), $all, self::SCALE)), 2));
        $most   = $programme->redeem_max_percent ? Decimal::min($left, bcdiv(bcmul($left, (string) $programme->redeem_max_percent, self::SCALE), '100', 2)) : $left;

        if (bccomp($amount, $most, 2) > 0) {
            $fewer = (int) bcdiv(bcmul(bcmul($most, $rate, self::SCALE), (string) $programme->redeem_points, self::SCALE), (string) $programme->redeem_value, 0);
            $part  = $programme->redeem_max_percent && $programme->redeem_max_percent < 100 ? $programme->redeem_max_percent : null;

            if ($store) {
                $with = ['points' => number_format($fewer), 'name' => $name, 'percent' => $part];

                return ['refused' => $part !== null
                    ? __(':Name pay at most :percent% of an order - :points :name on this one.', $with)
                    : __(':Name pay no more than the order comes to - :points :name on this one.', $with)];
            }

            return ['refused' => ($part !== null ? "{$this->title($name)} pay at most {$part}% of a sale" : "{$this->title($name)} pay no more than the sale comes to").' - '.number_format($fewer)." {$name} on this one."];
        }

        return ['points' => $points, 'amount' => $amount, 'base' => $base, 'membership' => $membership];
    }

    /**
     * Doc 21 Phase G3b: the points $contactId may spend in $family's sales at
     * $locationId - their membership's available points and its points' name -
     * none while Loyalty is off, or while none of theirs redeem there.
     *
     * @return array{available: int, name: string}|null
     */
    public function available(Workspace $workspace, ?int $contactId, ?int $locationId, string $family = 'sales'): ?array
    {
        if (! WorkspaceApps::for($workspace)->has('loyalty')) {
            return null;
        }

        $membership = $this->redeeming($workspace, $contactId, $family, $locationId, false);

        return $membership ? ['available' => (int) $membership->available_points, 'name' => $membership->programme->points_name ?: __('points')] : null;
    }

    /** $taken refused at the form's points field. */
    public function refuseIf(?array $taken): void
    {
        if (isset($taken['refused'])) {
            throw ValidationException::withMessages(['loyalty_points' => $taken['refused']]);
        }
    }

    /**
     * Draft $document issued - inside the transaction issuing it: the points it
     * holds checked again, their member locked, and spent. What they take off
     * stays as the draft was saved with.
     */
    public function redeem(Workspace $workspace, SalesDocument $document, string $family = 'sales'): void
    {
        $points = (int) $document->points_redeemed;

        if ($points <= 0) {
            return;
        }

        $on         = WorkspaceApps::for($workspace)->has('loyalty');
        $membership = $on ? $this->redeeming($workspace, $document->contact_id, $family, $document->location_id, true) : null;
        $refused    = match (true) {
            ! $on                                   => 'the Loyalty app is off.',
            ! $membership                           => 'the customer has no loyalty membership whose points are redeemed here.',
            $points > $membership->available_points => 'the customer has '.number_format($membership->available_points).' available.',
            default                                  => null,
        };

        if ($refused) {
            throw ValidationException::withMessages(['loyalty_points' => "The ".number_format($points)." points cannot be redeemed now: {$refused} ".($family === 'pos' ? 'Take them off the sale to complete it.' : 'Take them off the invoice to issue it.')]);
        }

        $this->ledger->post($membership, $this->today($workspace), [
            'type'              => LoyaltyPointEntry::REDEEMED,
            'points'            => -$points,
            'value'             => Decimal::round(bcmul((string) $document->points_discount, (string) $document->exchange_rate, self::SCALE)),
            'sales_document_id' => $document->id,
            'reason'            => 'Redeemed on '.$this->named($document),
            'user_id'           => $document->updated_by,
            'source'            => LoyaltyPointEntry::SOURCE_API,
        ]);
    }

    /**
     * Invoice $invoice voided, credited or a credit note of it voided - inside
     * the transaction doing it: of the points it spent, what is owed back now
     * given back - all of them once it is voided or credited in full, else the
     * share its credit notes credit - or, a credit note voided, taken again,
     * as far as the member has them.
     */
    public function follow(SalesDocument $invoice): void
    {
        if ((int) $invoice->points_redeemed <= 0) {
            return;
        }

        $workspace = $this->sales->workspaceOf($invoice);
        $day       = $this->today($workspace);

        foreach ($this->sales->redeemingFrom($invoice->id) as $held) {
            $membership = $this->memberships->locked($held);

            if (! $membership || $membership->status === LoyaltyMembership::CLOSED) {
                continue;
            }

            $spent  = $this->sales->redeemedFrom($membership, $invoice->id);
            $change = $this->owedBack($invoice, $spent['spent']) - $spent['back'];
            $change = $change < 0 ? -min(-$change, $membership->available_points) : $change;

            if ($change === 0) {
                continue;
            }

            $this->ledger->post($membership, $day, [
                'type'              => LoyaltyPointEntry::REDEEMED,
                'points'            => $change,
                'sales_document_id' => $invoice->id,
                'expires_on'        => $change > 0 ? $this->ledger->expiryFrom($day, $membership->programme->expiry_months) : null,
                'reason'            => ($change > 0 ? 'Given back: ' : 'Redeemed again: ').$this->named($invoice).($invoice->status === SalesDocumentStatus::Void ? ' voided' : ' credited'),
                'source'            => LoyaltyPointEntry::SOURCE_API,
            ]);
        }
    }

    /**
     * Doc 21 Phase G3e: the points $spent (take()'s, their member locked) on
     * $order, an online order just placed - inside the transaction placing it:
     * taken from the member now, linked to the order until its invoice is
     * issued (invoicedOrder()).
     */
    public function spendOrder(Workspace $workspace, EcommerceOrder $order, array $spent): void
    {
        $this->ledger->post($spent['membership'], $this->today($workspace), [
            'type'               => LoyaltyPointEntry::REDEEMED,
            'points'             => -$spent['points'],
            'value'              => $spent['base'],
            'ecommerce_order_id' => $order->id,
            'reason'             => "Redeemed on order {$order->number}",
            'source'             => LoyaltyPointEntry::SOURCE_STOREFRONT,
        ]);
    }

    /**
     * Doc 21 Phase G3e: the points $order spent, linked to $invoice - the
     * order's invoice, issued as it is confirmed - so voiding or crediting it
     * gives them back, as any invoice's (follow()).
     */
    public function invoicedOrder(EcommerceOrder $order, SalesDocument $invoice): void
    {
        if ((int) $order->points_redeemed > 0) {
            $this->sales->linkOrder($order->id, $invoice->id);
        }
    }

    /**
     * Doc 21 Phase G3e: $order cancelled before its invoice was issued -
     * inside the transaction cancelling it: the points it spent given back,
     * never to a closed membership. Those its invoice holds come back as the
     * invoice is voided or credited (follow()).
     */
    public function releaseOrder(Workspace $workspace, EcommerceOrder $order): void
    {
        if ((int) $order->points_redeemed <= 0) {
            return;
        }

        $day = $this->today($workspace);

        foreach ($this->sales->redeemingFromOrder($order->id) as $held) {
            $membership = $this->memberships->locked($held);

            if (! $membership || $membership->status === LoyaltyMembership::CLOSED) {
                continue;
            }

            $spent = $this->sales->redeemedFromOrder($membership, $order->id);
            $back  = $spent['spent'] - $spent['back'];

            if ($back <= 0) {
                continue;
            }

            $this->ledger->post($membership, $day, [
                'type'               => LoyaltyPointEntry::REDEEMED,
                'points'             => $back,
                'ecommerce_order_id' => $order->id,
                'expires_on'         => $this->ledger->expiryFrom($day, $membership->programme->expiry_months),
                'reason'             => "Given back: order {$order->number} cancelled",
                'source'             => LoyaltyPointEntry::SOURCE_API,
            ]);
        }
    }

    /** What $points of $programme's are worth redeemed, in the base currency - rounded down to the cent. */
    public function worth(LoyaltyProgramme $programme, int $points): string
    {
        return bcdiv(bcmul((string) $points, (string) $programme->redeem_value, self::SCALE), (string) $programme->redeem_points, 2);
    }

    /** Of the $spent points of $invoice, those owed back: all once voided or credited in full, else its credited share, rounded down. */
    private function owedBack(SalesDocument $invoice, int $spent): int
    {
        $total    = (string) $invoice->grand_total;
        $credited = (string) $invoice->credited_amount;

        return match (true) {
            $invoice->status === SalesDocumentStatus::Void, bccomp($credited, $total, 2) >= 0 => $spent,
            Decimal::isZero($total), Decimal::isZero($credited)                                => 0,
            default                                                                           => (int) bcdiv(bcmul((string) $spent, $credited, self::SCALE), $total, 0),
        };
    }

    /**
     * The first open membership of $contactId's, oldest first, whose points are
     * redeemed in $family's sales at $locationId: the member active, the
     * programme active or paused, a rate set, the channel and the location its
     * own. Locked when $lock.
     */
    private function redeeming(Workspace $workspace, ?int $contactId, string $family, ?int $locationId, bool $lock): ?LoyaltyMembership
    {
        if (! $contactId) {
            return null;
        }

        $channel = array_search($family, LoyaltyProgramme::CHANNEL_APPS, true);

        foreach ($this->sales->openMembershipsOf($workspace->id, $contactId) as $open) {
            $membership = $lock ? $this->memberships->locked($open) : $this->memberships->withProgramme($open);
            $programme  = $membership?->programme ? $this->sales->withEarning($membership->programme) : null;

            if ($membership?->status === LoyaltyMembership::ACTIVE && $programme
                && in_array($programme->status, [LoyaltyProgramme::ACTIVE, LoyaltyProgramme::PAUSED], true)
                && $programme->redeem_points && bccomp((string) $programme->redeem_value, '0', 2) > 0
                && $channel !== false && in_array($channel, $programme->channels ?? [], true)
                && ($programme->all_locations || ($locationId !== null && $programme->locations->contains('id', $locationId)))) {
                return $membership;
            }
        }

        return null;
    }

    private function named(SalesDocument $document): string
    {
        return 'invoice '.($document->number ?? '#'.$document->id);
    }

    private function title(string $name): string
    {
        return ucfirst($name);
    }

    private function today(Workspace $workspace): string
    {
        return $this->calendar->today($workspace)->toDateString();
    }
}
