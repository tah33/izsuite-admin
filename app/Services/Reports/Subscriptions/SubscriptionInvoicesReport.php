<?php

namespace App\Services\Reports\Subscriptions;

use App\Enums\SalesDocumentStatus;
use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use App\Support\Decimal;

/**
 * Recurring Invoices (Doc 20 section 20.35 - Phase J3a): every invoice the
 * Subscriptions app made with its date in the period, the earliest first,
 * opening it - its customer, the billing periods it bills, how it stands
 * (a draft to review, issued, e-mailed or void), its total and what is
 * left to pay; the issued ones counted, in the base currency at each one's
 * rate.
 */
class SubscriptionInvoicesReport extends SubscriptionReport
{
    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $base     = $workspace->base_currency;
        $app      = $this->appId($workspace);
        $invoices = $app === null ? collect() : $this->reports->madeInvoices($workspace, $app, $filters['from'], $filters['to'], $filters);
        $ids      = $invoices->map(fn (object $invoice) => (int) $invoice->id)->all();
        $billing  = [];
        $emailed  = array_flip($this->reports->emailed($workspace, $ids));
        $rows     = [];
        $issued   = ['count' => 0, 'total' => '0.00', 'balance' => '0.00'];
        $drafts   = 0;

        foreach ($this->reports->invoicePeriods($workspace, $ids) as $period) {
            $billing[(int) $period->sales_document_id][] = $this->reference($period);
        }

        foreach ($invoices as $invoice) {
            $status  = $invoice->status;
            $open    = $status === SalesDocumentStatus::Issued->value;
            $total   = Decimal::round(Decimal::of($invoice->base_grand_total));
            $balance = $open ? $this->figures->base($invoice->balance_due, $invoice->exchange_rate) : null;
            $drafts += $status === SalesDocumentStatus::Draft->value ? 1 : 0;

            if ($open) {
                $issued = ['count' => $issued['count'] + 1, 'total' => $this->add($issued['total'], $total), 'balance' => $this->add($issued['balance'], $balance)];
            }

            $rows[] = [
                'number'   => $invoice->number ?? 'Draft',
                'date'     => $this->dayOn($invoice->document_date),
                'customer' => $invoice->contact_name ?? 'Removed',
                'billing'  => implode(', ', array_unique($billing[(int) $invoice->id] ?? [])),
                'status'   => match (true) {
                    $status === SalesDocumentStatus::Draft->value => 'Draft',
                    $status === SalesDocumentStatus::Void->value  => 'Void',
                    isset($emailed[(int) $invoice->id])           => 'Issued, e-mailed',
                    default                                       => 'Issued',
                },
                'total'    => $total,
                'balance'  => $balance,
                'link'     => "/sales/invoices/{$invoice->id}",
            ];
        }

        return new ReportTable(
            title: $filters['report_name'] ?? 'Recurring Invoices',
            period: $this->scope($filters),
            columns: [
                $this->column('number', 'Invoice'),
                $this->column('date', 'Date', 'date'),
                $this->column('customer', 'Customer'),
                $this->column('billing', 'Billing'),
                $this->column('status', 'Status'),
                $this->column('total', 'Total', 'money', $base),
                $this->column('balance', 'Balance Due', 'money', $base),
            ],
            rows: $rows,
            totals: $issued['count'] === 0 ? [] : ['number' => 'Total', 'total' => $issued['total'], 'balance' => $issued['balance']],
            summary: [
                ['label' => 'Invoices Issued', 'value' => (string) $issued['count'], 'currency' => null, 'type' => 'number'],
                ['label' => 'Invoiced', 'value' => $issued['total'], 'currency' => $base],
                ['label' => 'Balance Due', 'value' => $issued['balance'], 'currency' => $base],
                ['label' => 'Drafts to Review', 'value' => (string) $drafts, 'currency' => null, 'type' => 'number'],
            ],
            notes: [
                "Each invoice Subscriptions made dated in the period, opening it. Billing: the billing periods it bills, as their subscription's page names them - SUB-00001/3, its third period; /Setup, a trial's one-time charges; /Partial, the days before its billing day; /Change 2, a change's charges; /Resumed, the rest of a paused period; /Usage, an ended one's last usage. Status: a draft to review, issued, e-mailed (an e-mail of it sent), or void.",
                "Total and Balance Due: tax included, in the base currency at each invoice's own rate; the totals are of the issued ones - drafts and void ones listed, not counted. A plan bought at a storefront has its first period billed on its online order's invoice: eCommerce's, not here.",
            ],
        );
    }
}
