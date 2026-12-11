<?php

namespace App\Services\Api\Subscriptions;

use App\Enums\SalesDocumentStatus;
use App\Models\User\CustomerPlan;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\SalesDocumentLine;
use App\Repositories\User\CustomerSubscriptionPeriodRepository;
use App\Services\Api\Sales\CreditNoteLines;
use App\Support\Decimal;
use Carbon\CarbonImmutable;

/**
 * The credit of a subscription's unused days as it is cancelled within a
 * billing period it was invoiced for (Doc 20 section 20.22 - Phase E1):
 * each of that period's own invoice lines - what its lines billed for the
 * period, not its days before its anchor, a change's charge or a one-time
 * charge - credited for the days from its cancellation to the period's
 * last, its unit price prorated to the cent, its discount alike; a per-unit
 * line at the quantity it now takes at most, fewer already credited by a
 * change. Billed in arrears, a period is billed as it ends: nothing to
 * credit.
 */
class CustomerSubscriptionCancellationCredit
{
    public function __construct(
        protected CustomerSubscriptionPeriodRepository $periods,
        protected CustomerSubscriptionSchedule $schedule,
        protected CreditNoteLines $creditNoteLines,
    ) {}

    /**
     * The period $from falls in, and the credit of its days from $from -
     * with why there is none. Null: no period has days unused - it is billed
     * in arrears, or $from is before its first period, or a period's first
     * day, or (Phase E2a) in a period kept as not billed, begun while paused.
     *
     * @return array{period: array{reference: string, starts_on: string, ends_on: string, days: int, of_days: int}, invoice: ?\App\Models\User\SalesDocument, lines: list<array<string, mixed>>, amount: string, why: ?string}|null
     */
    public function quote(CustomerSubscription $subscription, string $from): ?array
    {
        if ($subscription->timing === CustomerPlan::IN_ARREARS || $from < $subscription->anchor_date->toDateString()) {
            return null;
        }

        // Phase E2b: as a pause that extended its term re-anchored it - a period extended counts its own days, not those paused.
        [$sequence, $start, $end, $own] = $this->schedule->periodAt($subscription, $from);

        if ($start->toDateString() >= $from) {
            return null;
        }

        $reference = "{$subscription->number}/".($sequence + 1);
        $period    = [
            'reference' => $reference,
            'starts_on' => $start->toDateString(),
            'ends_on'   => $end->toDateString(),
            'days'      => min((int) CarbonImmutable::parse($from)->diffInDays($end) + 1, $own),
            'of_days'   => $own,
        ];
        $row = $this->periods->findBySequence($subscription, $sequence);

        // Phase E2a: begun while it was paused, its billing stopped - never billed, so nothing of it is unused.
        if ($row?->status === CustomerSubscriptionPeriod::PAUSED) {
            return null;
        }

        $invoice = $row?->status === CustomerSubscriptionPeriod::INVOICED ? $row->invoice : null;

        $why = match (true) {
            $invoice === null || $invoice->status === SalesDocumentStatus::Void => "{$reference} is not invoiced: nothing of it is credited.",
            $invoice->status === SalesDocumentStatus::Draft                     => "{$reference}'s invoice is a draft for review: issue it in Sales first, to credit its unused days.",
            default                                                             => null,
        };

        if ($why !== null) {
            return ['period' => $period, 'invoice' => null, 'lines' => [], 'amount' => '0.00', 'why' => $why];
        }

        $lines = $this->lines($subscription, $row, $invoice, $period, $from);

        return [
            'period'  => $period,
            'invoice' => $invoice,
            'lines'   => $lines,
            'amount'  => Decimal::sum(array_map(fn (array $line) => $line['net'], $lines)),
            'why'     => $lines === [] ? "{$reference}'s invoice has nothing of its lines left to credit." : null,
        ];
    }

    /** Each of the period's own invoice lines, credited for its days from $from. @return list<array<string, mixed>> */
    private function lines(CustomerSubscription $subscription, CustomerSubscriptionPeriod $row, $invoice, array $period, string $from): array
    {
        $invoice->loadMissing('lines');
        $left  = $this->creditNoteLines->remaining($invoice);
        $now   = $subscription->lines->concat($subscription->addons)->keyBy('id');
        $words = "Unused: {$period['days']} of {$period['of_days']} days, ".date('d M Y', strtotime($from)).' to '.date('d M Y', strtotime($period['ends_on']))."\n{$subscription->number}: cancelled";
        $lines = [];

        foreach ($invoice->lines as $line) {
            if (! $this->periodsOwn($line, $row, $period['reference'])) {
                continue;
            }

            $kept     = $now->get($line->customer_subscription_line_id);
            $quantity = (string) $line->quantity;

            // A per-unit line at the quantity it now takes at most; one let go was credited by its change.
            if ($line->customer_subscription_line_id !== null) {
                if ($kept === null) {
                    continue;
                }

                if ($kept->billing_model === CustomerPlan::PER_UNIT) {
                    $quantity = Decimal::min((string) $kept->quantity, $quantity);
                }
            }

            $quantity = Decimal::min($quantity, $left[$line->id]['remaining_quantity'] ?? '0');

            if (bccomp($quantity, '0', 3) <= 0) {
                continue;
            }

            $price    = Decimal::round(bcdiv(bcmul((string) $line->unit_price, (string) $period['days'], 10), (string) $period['of_days'], 10));
            $amount   = Decimal::round(bcmul($quantity, $price, 10));
            $share    = bcdiv(bcmul($quantity, (string) $period['days'], 10), bcmul((string) $line->quantity, (string) $period['of_days'], 10), 10);
            $discount = Decimal::min(Decimal::round(bcmul((string) ($line->discount_amount ?? '0'), $share, 10)), $amount);
            $net      = bcsub($amount, $discount, 2);

            if (Decimal::isZero($net) || bccomp($net, $left[$line->id]['remaining_amount'] ?? '0', 2) > 0) {
                continue;
            }

            $lines[] = [
                'source_line_id' => $line->id,
                'name'           => $line->name,
                'quantity'       => $quantity,
                'unit_price'     => $price,
                'description'    => $words,
                'discount'       => $discount,
                'net'            => $net,
            ];
        }

        return $lines;
    }

    /**
     * Whether $line bills $row's period itself: marked so (Phase E1) - or,
     * before lines were marked, saying the period's reference ("SUB-00001/3:").
     */
    private function periodsOwn(SalesDocumentLine $line, CustomerSubscriptionPeriod $row, string $reference): bool
    {
        if ((int) $line->customer_subscription_period_id !== (int) $row->id) {
            return false;
        }

        return $line->customer_subscription_charge !== null
            ? $line->customer_subscription_charge === 'period'
            : str_contains((string) $line->description, "{$reference}: ");
    }
}
