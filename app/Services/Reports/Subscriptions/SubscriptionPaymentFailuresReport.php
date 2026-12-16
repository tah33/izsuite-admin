<?php

namespace App\Services\Reports\Subscriptions;

use App\Enums\SalesDocumentStatus;
use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use App\Support\Decimal;

/**
 * Payment Failures (Doc 20 section 20.35 - Phase J3b): each payment for a
 * subscription's invoice that failed in the period - one recorded and then
 * reversed as failed (Phase G3b), or one its customer reported through the
 * invoice's payment link and that was marked not received (Phase G3a) - by
 * when, opening its invoice: the subscriptions it bills, the payment and
 * why it failed, and how the invoice stands today; in the base currency at
 * each invoice's rate.
 */
class SubscriptionPaymentFailuresReport extends SubscriptionReport
{
    /** How an invoice's payments stand today, as Paid Since says it. */
    private const STANDING = ['paid' => 'Paid', 'partially_paid' => 'Part paid', 'unpaid' => 'Not yet', 'refunded' => 'Refunded'];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $base            = $workspace->base_currency;
        [$since, $until] = $this->instants($workspace, $filters);
        $days            = [];

        // A payment reversed as failed is named by the payment_failed events written for it - one for each subscription its invoice bills.
        foreach ($this->reports->failedPaymentNotes($workspace, $filters['from'], $filters['to']) as $event) {
            if (preg_match('/^Payment (\S+) for invoice /', (string) $event->note, $named)) {
                $days[$named[1]] ??= $this->dayOn($event->effective_on);
            }
        }

        $failures = [
            ...$this->reports->reversedPayments($workspace, array_map('strval', array_keys($days)), $filters)
                ->map(fn (object $payment) => [$payment, 'Payment reversed as failed', $days[$payment->receipt]])->all(),
            ...$this->reports->unreceivedPayments($workspace, $since, $until, $filters)
                ->map(fn (object $report) => [$report, 'Reported, not received', $this->dayOf($workspace, (string) $report->happened_at)])->all(),
        ];
        usort($failures, fn (array $a, array $b) => [(string) $a[0]->happened_at, (int) $a[0]->id] <=> [(string) $b[0]->happened_at, (int) $b[0]->id]);

        $billed = [];

        foreach ($this->reports->invoicePeriods($workspace, array_values(array_unique(array_map(fn (array $failure) => (int) $failure[0]->id, $failures)))) as $period) {
            $billed[(int) $period->sales_document_id][(int) $period->subscription_id] = $period->number;
        }

        $rows   = [];
        $owed   = [];
        $failed = '0.00';
        $paid   = 0;

        foreach ($failures as [$failure, $what, $day]) {
            $void     = $failure->status === SalesDocumentStatus::Void->value;
            $amount   = $this->figures->base($failure->amount, $failure->exchange_rate);
            $standing = $void ? 'Void' : (self::STANDING[$failure->payment_status] ?? 'Not yet');
            $numbers  = $billed[(int) $failure->id] ?? [];
            ksort($numbers);

            if (! $void) {
                $owed[(int) $failure->id] = $this->figures->base($failure->balance_due, $failure->exchange_rate);
            }

            $failed = $this->add($failed, $amount);
            $paid  += $standing === 'Paid' ? 1 : 0;
            $rows[] = [
                'invoice'       => $failure->number ?? 'Draft',
                'day'           => $day,
                'customer'      => $failure->contact_name ?? 'Removed',
                'subscriptions' => implode(', ', $numbers),
                'what'          => $what,
                'paid_on'       => $this->dayOn($failure->paid_on),
                'amount'        => $amount,
                'why'           => (string) ($failure->reason ?? ''),
                'standing'      => $standing,
                'balance'       => $owed[(int) $failure->id] ?? null,
                'link'          => "/sales/invoices/{$failure->id}",
            ];
        }

        $due = Decimal::sum($owed);

        return new ReportTable(
            title: $filters['report_name'] ?? 'Payment Failures',
            period: $this->scope($filters),
            columns: [
                $this->column('invoice', 'Invoice'),
                $this->column('day', 'Failed On', 'date'),
                $this->column('customer', 'Customer'),
                $this->column('subscriptions', 'Subscription'),
                $this->column('what', 'What Happened'),
                $this->column('paid_on', 'Paid On', 'date'),
                $this->column('amount', 'Amount', 'money', $base),
                $this->column('why', 'Why'),
                $this->column('standing', 'Paid Since'),
                $this->column('balance', 'Balance Due', 'money', $base),
            ],
            rows: $rows,
            totals: $rows === [] ? [] : ['invoice' => 'Total', 'amount' => $failed, 'balance' => $due],
            summary: [
                ['label' => 'Payment Failures', 'value' => (string) count($rows), 'currency' => null, 'type' => 'number'],
                ['label' => 'Amount Failed', 'value' => $failed, 'currency' => $base],
                ['label' => 'Paid Since', 'value' => (string) $paid, 'currency' => null, 'type' => 'number'],
                ['label' => 'Still Due', 'value' => $due, 'currency' => $base],
            ],
            notes: [
                "Each payment for a subscription's invoice that failed in the period, the earliest first, opening its invoice: a payment recorded and then reversed as failed - on the day it was reversed - or one its customer reported through the invoice's payment link that was marked not received - on the day it was marked. Paid On: the day it was paid, or its customer says it was. Amount: what failed, in the base currency at the invoice's own rate.",
                "Paid Since and Balance Due: how its invoice stands today - paid, part paid or not yet, and what is left to pay, an invoice failed more than once counted once in the total. A payment reversed for another reason - recorded twice, or on the wrong invoice - is not a failure, and not listed.",
            ],
        );
    }
}
