<?php

namespace App\Services\Reports\Subscriptions;

use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;

/**
 * Missed and Failed Invoicing (Doc 20 section 20.35 - Phase J3a): each
 * billing period due to be invoiced in the period whose invoice was made
 * after its day - missed, the schedule not having run, and caught up, a
 * draft to review where Settings say so - or failed, tried again on each
 * run until it is made; by its day, opening its subscription: when it was
 * made, its invoice, the tries and why.
 */
class SubscriptionInvoicingIssuesReport extends SubscriptionReport
{
    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $rows    = [];
        $counted = ['late' => 0, 'drafts' => 0, 'failed' => 0];

        foreach ($this->reports->invoicingIssues($workspace, $filters['from'], $filters['to'], $filters) as $issue) {
            $failed = $issue->status === CustomerSubscriptionPeriod::FAILED;
            $draft  = ! $failed && $issue->sent_as === CustomerSubscriptionPeriod::SENT_DRAFT;
            $counted[$failed ? 'failed' : 'late']++;
            $counted['drafts'] += $draft ? 1 : 0;
            $rows[]             = [
                'billing'  => $this->reference($issue),
                'customer' => $issue->contact_name ?? 'Removed',
                'due'      => $this->dayOn($issue->bill_on),
                'made'     => $this->dayOn($issue->invoiced_on),
                'invoice'  => $issue->invoice_id === null ? '' : ($issue->invoice_number ?? 'Draft'),
                'outcome'  => match (true) {
                    $failed => 'Failed',
                    $draft  => 'Made late, as a draft',
                    default => 'Made late',
                },
                'attempts' => (int) $issue->attempts,
                'note'     => $issue->note ?? '',
                'link'     => "/subscriptions/{$issue->id}",
            ];
        }

        return new ReportTable(
            title: $filters['report_name'] ?? 'Missed and Failed Invoicing',
            period: $this->scope($filters),
            columns: [
                $this->column('billing', 'Billing'),
                $this->column('customer', 'Customer'),
                $this->column('due', 'Due On', 'date'),
                $this->column('made', 'Made On', 'date'),
                $this->column('invoice', 'Invoice'),
                $this->column('outcome', 'What Happened'),
                $this->column('attempts', 'Tries', 'number'),
                $this->column('note', 'Why'),
            ],
            rows: $rows,
            summary: [
                ['label' => 'Made Late', 'value' => (string) $counted['late'], 'currency' => null, 'type' => 'number'],
                ['label' => 'Made as Drafts', 'value' => (string) $counted['drafts'], 'currency' => null, 'type' => 'number'],
                ['label' => 'Failed', 'value' => (string) $counted['failed'], 'currency' => null, 'type' => 'number'],
            ],
            notes: [
                "Each billing period due to be invoiced in the period - its day its first, billed in advance, or the day after its last, in arrears - whose invoice was made after that day, or failed. Made late: its day missed, the schedule not having run, and caught up - as a draft to review where Settings → Customer Subscriptions say so for missed invoices. Failed: its invoice could not be made, tried again on each of the schedule's runs until it is - then listed as made late, if that was after its day. Tries: how many times its invoice was made or tried.",
            ],
        );
    }
}
