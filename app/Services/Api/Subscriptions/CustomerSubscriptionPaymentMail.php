<?php

namespace App\Services\Api\Subscriptions;

use App\Mail\RecordMail;
use App\Models\User\CustomerSubscriptionPaymentReport;
use App\Models\User\SalesDocument;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerSubscriptionPaymentReportRepository;
use App\Repositories\User\EmailSettingRepository;
use App\Services\Api\Documents\EmailSettingService;
use Illuminate\Support\Facades\Mail;

/**
 * What a subscription invoice's customer is e-mailed about paying it (Doc 20
 * Phase G3a), in the business's name, as Settings → Email sends: its payment
 * link, and that a payment they reported never reached the business - or
 * (Phase G3b) that a payment of theirs failed and was reversed - each with
 * the link, to see the invoice, how to pay it, and tell of a payment - and
 * (Phase H1) the link to their customer portal.
 */
class CustomerSubscriptionPaymentMail
{
    public function __construct(
        protected EmailSettingRepository $emailSettings,
        protected EmailSettingService $emailSettingService,
        protected CustomerSubscriptionPaymentReportRepository $reports,
    ) {}

    /** Send Payment Link's e-mail, to its customer: $due as CustomerSubscriptionPaymentLink::dueWords() says it. */
    public function link(Workspace $workspace, SalesDocument $invoice, string $url, ?string $due): void
    {
        $balance = $this->money($invoice->currency, $invoice->balance_due);

        $this->send($workspace, $invoice->contact->email, "Invoice {$invoice->number}: {$balance} to pay",
            "Dear {$invoice->contact->name},\n\nInvoice {$invoice->number}{$this->billing($invoice)} has {$balance} to pay".($due ? ", {$due}" : '').".\n\n"
            ."See it and how to pay it - and tell us once you have paid - here:\n{$url}");
    }

    /** That $report's payment never reached the business: why, and the link to pay - false when its customer has no e-mail address. */
    public function notReceived(Workspace $workspace, SalesDocument $invoice, CustomerSubscriptionPaymentReport $report, string $url): bool
    {
        $contact = $invoice->contact;

        if (! filled($contact?->email)) {
            return false;
        }

        $this->send($workspace, $contact->email, "Your payment for invoice {$invoice->number} has not reached us",
            "Dear {$contact->name},\n\nThe payment of {$this->money($report->currency, $report->amount)} you told us you made on {$this->day($workspace, $report->paid_on->toDateString())} for invoice {$invoice->number}"
            .", into {$report->into()}".($report->reference ? ", reference {$report->reference}" : '').", has not reached us: {$report->reason}\n\n"
            ."Invoice {$invoice->number} has {$this->money($invoice->currency, $invoice->balance_due)} still to pay. See it and how to pay it - and tell us once you have paid - here:\n{$url}");

        return true;
    }

    /**
     * Phase G3b: that their payment on $invoice failed and was reversed -
     * $paid as "USD 50.00 on 14 Dec 2026, reference CHQ-1", its receipt's
     * number - why, and the link to pay; false without an e-mail address.
     */
    public function failed(Workspace $workspace, SalesDocument $invoice, string $paid, string $receipt, string $reason, string $url): bool
    {
        $contact = $invoice->contact;

        if (! filled($contact?->email)) {
            return false;
        }

        $this->send($workspace, $contact->email, "Your payment for invoice {$invoice->number} has failed",
            "Dear {$contact->name},\n\nYour payment for invoice {$invoice->number} - {$paid}, receipt {$receipt} - has failed: {$reason}\n\n"
            ."Invoice {$invoice->number} has {$this->money($invoice->currency, $invoice->balance_due)} to pay. See it and how to pay it - and tell us once you have paid - here:\n{$url}");

        return true;
    }

    /** Phase H1: the link to their customer portal - their subscriptions and invoices - to $to. */
    public function portal(Workspace $workspace, string $to, string $name, string $url): void
    {
        $business = $this->emailSettingService->senderName($workspace, $this->emailSettings->forWorkspace($workspace));

        $this->send($workspace, $to, "Your subscriptions with {$business}",
            "Dear {$name},\n\nSee your subscriptions with {$business} - what each one bills and when - and your invoices, to see and pay them, here:\n{$url}\n\n"
            .'Keep this link to yourself: it opens your page without signing in.');
    }

    /** "USD 1,250.00" */
    public function money(string $currency, string|float|null $amount): string
    {
        return "{$currency} ".number_format((float) $amount, 2);
    }

    /** A day as the business writes it. */
    public function day(Workspace $workspace, string $day): string
    {
        return date($workspace->date_format ?: 'd M Y', strtotime($day));
    }

    /** " for your subscription SUB-00001 to Gold" - its subscriptions, once combined. */
    private function billing(SalesDocument $invoice): string
    {
        $subscriptions = $this->reports->subscriptionsOf($invoice);

        return match ($subscriptions->count()) {
            0       => '',
            1       => " for your subscription {$subscriptions->first()->number}".($subscriptions->first()->plan ? " to {$subscriptions->first()->plan->name}" : ''),
            default => ' for your subscriptions '.$subscriptions->pluck('number')->join(', ', ' and '),
        };
    }

    private function send(Workspace $workspace, string $to, string $subject, string $body): void
    {
        $setting = $this->emailSettings->forWorkspace($workspace);
        $sender  = $this->emailSettingService->senderName($workspace, $setting);

        Mail::to($to)->queue(new RecordMail($subject, "{$body}\n\n{$sender}", $sender, $this->emailSettingService->replyTo($workspace, $setting), []));
    }
}
