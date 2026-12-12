<?php

namespace App\Services\Api\Subscriptions;

use App\Enums\SalesDocumentStatus;
use App\Models\User\CustomerPlan;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionPause;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\SalesDocument;
use App\Models\User\SalesDocumentLine;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerSubscriptionPeriodRepository;
use App\Services\Api\Sales\CreditNoteLines;
use App\Services\Api\Sales\CreditNoteService;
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
 *
 * Phase E2c: a pause's prorated adjustment credits the period it is paused
 * in alike, from the day it is paused - on its first day, the whole of it,
 * invoiced that morning - its lines saying so. Where a pause charged the
 * rest of the period as it resumed, those days are credited from the
 * invoice that charged them (its lines' charge resume), as they were billed.
 *
 * Phase E3a: a plan change prorated credits the plan it left alike, from the
 * day it takes effect - on a period's first day, invoiced already, the whole
 * of it - before its lines are let go.
 */
class CustomerSubscriptionCancellationCredit
{
    /** What the days credited were: unused as it is cancelled, or (Phase E2c) paused. */
    public const CANCELLED = 'cancelled';

    public const PAUSED = 'paused';

    /** Phase E3a: the plan it left, from the day it changed plan - on a period's first day, invoiced already, the whole of it. */
    public const CHANGED = 'changed';

    public function __construct(
        protected CustomerSubscriptionPeriodRepository $periods,
        protected CustomerSubscriptionSchedule $schedule,
        protected CreditNoteLines $creditNoteLines,
        protected CreditNoteService $creditNotes,
    ) {}

    /**
     * The period $from falls in, and the credit of its days from $from - with
     * why there is none. Null: no period has days unused - it is billed in
     * arrears, or $from is before its first period, or a period's first day,
     * or (Phase E2a) in a period kept as not billed, begun while paused. $as:
     * what the days were - unused as it is cancelled, or (Phase E2c) paused:
     * from a period's first day, invoiced already, the whole of it.
     *
     * @return array{period: array{reference: string, starts_on: string, ends_on: string, days: int, of_days: int}, invoice: ?\App\Models\User\SalesDocument, lines: list<array<string, mixed>>, amount: string, why: ?string}|null
     */
    public function quote(CustomerSubscription $subscription, string $from, string $as = self::CANCELLED): ?array
    {
        if ($subscription->timing === CustomerPlan::IN_ARREARS || $from < $subscription->anchor_date->toDateString()) {
            return null;
        }

        // Phase E2b: as a pause that extended its term re-anchored it - a period extended counts its own days, not those paused.
        [$sequence, $start, $end, $own] = $this->schedule->periodAt($subscription, $from);

        if ($start->toDateString() > $from || ($start->toDateString() === $from && $as === self::CANCELLED)) {
            return null;
        }

        $reference = "{$subscription->number}/".($sequence + 1);
        $what      = match ($as) {
            self::PAUSED  => 'its days from the pause',
            self::CHANGED => 'its days on its old plan',
            default       => 'its unused days',
        };
        $charged   = $this->chargedAsResumed($subscription, $sequence, $from);

        // Phase E2c: the rest of it charged as it resumed from a pause - credited from what charged it.
        if ($charged !== null) {
            return $this->fromCharge($subscription, $charged, $reference, $from, $as, $what);
        }

        $period = [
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
        $why     = $this->why($reference, $invoice, $what, $as);

        if ($why !== null) {
            return ['period' => $period, 'invoice' => null, 'lines' => [], 'amount' => '0.00', 'why' => $why];
        }

        $lines = $this->lines($subscription, $row, $invoice, $period, $from, $as, 'period');

        return [
            'period'  => $period,
            'invoice' => $invoice,
            'lines'   => $lines,
            'amount'  => Decimal::sum(array_map(fn (array $line) => $line['net'], $lines)),
            'why'     => $lines === [] ? "{$reference}'s invoice has nothing of its lines left to credit." : null,
        ];
    }

    /**
     * Its credit note of $credit, issued now, made by $user, for $reason -
     * its internal notes saying $notes.
     */
    public function issue(Workspace $workspace, array $credit, string $today, User $user, string $reason, string $notes): SalesDocument
    {
        $invoice = $credit['invoice'];
        $note    = $this->creditNotes->create($workspace, $invoice->id, $user, [
            'document_date'  => max($today, (string) $invoice->document_date),
            'reason'         => $reason,
            'internal_notes' => $notes,
            'lines'          => array_map(fn (array $line) => array_intersect_key($line, array_flip(['source_line_id', 'quantity', 'unit_price', 'description', 'discount'])), $credit['lines']),
        ]);

        return $this->creditNotes->issue($workspace, $note->id, $user);
    }

    /**
     * Phase E2c: the pause whose charge - the rest of period $sequence, as it
     * resumed - holds $from: the latest. None: no such charge.
     */
    private function chargedAsResumed(CustomerSubscription $subscription, int $sequence, string $from): ?CustomerSubscriptionPause
    {
        return $subscription->stoppedPauses
            ->filter(fn (CustomerSubscriptionPause $pause) => $pause->charge_sequence === $sequence && $pause->charge_from->toDateString() <= $from)
            ->last();
    }

    /**
     * Phase E2c: the credit of its days from $from out of those $pause
     * charged as it resumed - on the invoice that charged them, its own or
     * its next period's. Waiting for its next invoice, nothing of them is
     * billed yet.
     */
    private function fromCharge(CustomerSubscription $subscription, CustomerSubscriptionPause $pause, string $reference, string $from, string $as, string $what): array
    {
        $period = [
            'reference' => $reference,
            'starts_on' => $pause->charge_from->toDateString(),
            'ends_on'   => $pause->charge_until->toDateString(),
            'days'      => min((int) CarbonImmutable::parse($from)->diffInDays($pause->charge_until) + 1, $pause->charge_days),
            'of_days'   => $pause->charge_days,
        ];
        $row     = $pause->charge_period_id === null ? null : $this->periods->findOf($subscription, $pause->charge_period_id);
        $invoice = $row?->status === CustomerSubscriptionPeriod::INVOICED ? $row->invoice : null;
        $why     = $pause->chargeWaits()
            ? "{$reference}'s days from {$this->day($pause->charge_from->toDateString())} wait for its next invoice: nothing of them is billed yet."
            : $this->why($row?->reference() ?? $reference, $invoice, $what, $as);

        if ($why !== null) {
            return ['period' => $period, 'invoice' => null, 'lines' => [], 'amount' => '0.00', 'why' => $why];
        }

        $lines = $this->lines($subscription, $row, $invoice, $period, $from, $as, 'resume');

        return [
            'period'  => $period,
            'invoice' => $invoice,
            'lines'   => $lines,
            'amount'  => Decimal::sum(array_map(fn (array $line) => $line['net'], $lines)),
            'why'     => $lines === [] ? "{$row->reference()}'s invoice has nothing of its lines left to credit." : null,
        ];
    }

    /** Why $invoice - $reference's - cannot credit $what. None: it can. */
    private function why(string $reference, ?SalesDocument $invoice, string $what, string $as): ?string
    {
        return match (true) {
            $invoice === null || $invoice->status === SalesDocumentStatus::Void => $as !== self::CANCELLED
                ? "{$reference} is not invoiced: invoice it first, to credit {$what}."
                : "{$reference} is not invoiced: nothing of it is credited.",
            $invoice->status === SalesDocumentStatus::Draft                     => "{$reference}'s invoice is a draft for review: issue it in Sales first, to credit {$what}.",
            default                                                             => null,
        };
    }

    /**
     * Each of the period's own invoice lines - billing $charge: its period,
     * or (Phase E2c) its rest charged as it resumed - credited for its days
     * from $from.
     *
     * @return list<array<string, mixed>>
     */
    private function lines(CustomerSubscription $subscription, CustomerSubscriptionPeriod $row, $invoice, array $period, string $from, string $as, string $charge): array
    {
        $invoice->loadMissing('lines');
        $left  = $this->creditNoteLines->remaining($invoice);
        $now   = $subscription->lines->concat($subscription->addons)->keyBy('id');
        $words = ([self::PAUSED => 'Paused', self::CHANGED => 'Plan changed'][$as] ?? 'Unused').": {$period['days']} of {$period['of_days']} days, {$this->day($from)} to {$this->day($period['ends_on'])}\n{$subscription->number}: {$as}";
        $lines = [];

        foreach ($invoice->lines as $line) {
            if (! $this->periodsOwn($line, $row, $period['reference'], $charge)) {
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
     * Whether $line bills $row's period itself - or (Phase E2c) $charge, the
     * rest of one charged as it resumed: marked so (Phase E1) - or, before
     * lines were marked, saying the period's reference ("SUB-00001/3:").
     */
    private function periodsOwn(SalesDocumentLine $line, CustomerSubscriptionPeriod $row, string $reference, string $charge): bool
    {
        if ((int) $line->customer_subscription_period_id !== (int) $row->id) {
            return false;
        }

        return $line->customer_subscription_charge !== null
            ? $line->customer_subscription_charge === $charge
            : $charge === 'period' && str_contains((string) $line->description, "{$reference}: ");
    }

    private function day(string $day): string
    {
        return date('d M Y', strtotime($day));
    }
}
