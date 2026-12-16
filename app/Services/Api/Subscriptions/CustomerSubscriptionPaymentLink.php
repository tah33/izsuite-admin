<?php

namespace App\Services\Api\Subscriptions;

use App\Enums\DocumentType;
use App\Enums\SalesDocumentStatus;
use App\Models\User\CustomerSubscriptionPaymentReport;
use App\Models\User\DocumentLink;
use App\Models\User\SalesDocument;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\Shared\RowLockRepository;
use App\Repositories\User\CustomerSubscriptionPaymentReportRepository;
use App\Repositories\User\CustomerSubscriptionPeriodRepository;
use App\Repositories\User\DocumentLinkRepository;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Documents\DocumentLinks;
use App\Services\Documents\PaymentDetails;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\Notifications\Notice;
use App\Services\Shared\Notifications\NotificationAudience;
use App\Services\Shared\Notifications\Notifier;
use App\Services\Shared\WorkspaceAccess;
use App\Services\User\Apps\WorkspaceApps;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A subscription invoice's payment link (Doc 20 section 20.25 - Phase G3a):
 * its secure link (`/d/{token}`), which any e-mail of it can carry. While
 * the invoice is issued with something to pay, its page shows what is due
 * and how to pay it - the accounts it prints (`PaymentDetails`) - and takes
 * the customer's word that they paid: how much (the balance at most), on
 * what day (today at the latest), into which account - or another way -
 * their reference, name and note. One waits at a time, until the business
 * records it or marks it not received (CustomerSubscriptionPaymentReports);
 * nothing is paid till then. Each report is logged as the customer's doing,
 * and told to those who may record payments at its location. Send Payment
 * Link e-mails the link to the customer, under Send or Share.
 */
class CustomerSubscriptionPaymentLink
{
    use RefusesConflicts;

    public function __construct(
        protected DocumentLinkRepository $links,
        protected DocumentLinks $documentLinks,
        protected CustomerSubscriptionPaymentReportRepository $reports,
        protected CustomerSubscriptionPeriodRepository $periods,
        protected CustomerSubscriptionPaymentMail $mail,
        protected PaymentDetails $paymentDetails,
        protected RowLockRepository $rows,
        protected BusinessCalendar $calendar,
        protected WorkspaceAccess $access,
        protected NotificationAudience $audience,
        protected Notifier $notifier,
    ) {}

    /** What the link's page offers under its invoice: none unless a subscription's, issued with something to pay - and Subscriptions on. */
    public function screen(DocumentLink $link): ?array
    {
        $invoice = $link->linkable;

        if (! $invoice instanceof SalesDocument || ! $this->payable($invoice) || ! $this->on($link->workspace)) {
            return null;
        }

        $workspace = $link->workspace;
        $report    = $this->reports->waitingFor($invoice);

        return [
            'business' => $invoice->business_snapshot['name'] ?? $workspace->name,
            'number'   => $invoice->number,
            'balance'  => $this->mail->money($invoice->currency, $invoice->balance_due),
            'amount'   => (string) $invoice->balance_due,
            'due'      => $this->dueWords($workspace, $invoice),
            'today'    => $this->calendar->today($workspace)->toDateString(),
            'accounts' => $this->accounts($workspace, $invoice),
            'report'   => $report ? [
                'amount'    => $this->mail->money($report->currency, $report->amount),
                'paid_on'   => $this->mail->day($workspace, $report->paid_on->toDateString()),
                'into'      => $report->into(),
                'reference' => $report->reference,
            ] : null,
            'url'      => route('documents.public.payment', $link->token),
        ];
    }

    /**
     * $data as ReportInvoicePaymentRequest takes it, from where $source says.
     * What the page then says - null when the link no longer works.
     *
     * @param  array{ip: ?string, agent: ?string}  $source
     */
    public function report(string $token, array $data, array $source): ?string
    {
        $link = $this->links->findByToken($token);

        if (! $link || ! $this->documentLinks->works($link)) {
            return null;
        }

        $workspace = $link->workspace;

        // Doc 20 Phase J4a: while Subscriptions is off, nobody is there to check it.
        if (! $this->on($workspace)) {
            $this->wrong('amount', 'Payments are not reported here just now: please contact us to pay this invoice.');
        }

        [$invoice, $report] = DB::transaction(function () use ($link, $workspace, $data, $source) {
            $invoice = $this->rows->lock($link->linkable);

            if (! $this->payable($invoice)) {
                $this->wrong('amount', "Invoice {$invoice->number} has nothing left to pay.");
            }

            if ($this->reports->waitingFor($invoice)) {
                $this->wrong('amount', 'We have your payment already: we will confirm it once it reaches us.');
            }

            $amount = bcadd((string) $data['amount'], '0', 2);

            if (bccomp($amount, (string) $invoice->balance_due, 2) > 0) {
                $this->wrong('amount', "Invoice {$invoice->number} has {$this->mail->money($invoice->currency, $invoice->balance_due)} to pay: tell us of that much at most.");
            }

            if ($data['paid_on'] > $this->calendar->today($workspace)->toDateString()) {
                $this->wrong('paid_on', 'Give the day you paid: today at the latest.');
            }

            $account = filled($data['payment_account_id'] ?? null)
                ? (collect($this->accounts($workspace, $invoice))->firstWhere('id', (int) $data['payment_account_id']) ?? $this->wrong('payment_account_id', 'Choose one of the accounts shown - or Another Way.'))
                : null;

            return [$invoice, $this->reports->create($workspace, $invoice, [
                'payment_account_id' => $account['id'] ?? null,
                'account_name'       => $account['name'] ?? null,
                'amount'             => $amount,
                'paid_on'            => $data['paid_on'],
                'reference'          => $this->text($data['reference'] ?? null, 100),
                'name'               => $this->text($data['name'] ?? null, 100),
                'note'               => $this->text($data['note'] ?? null, 1000),
                'ip_address'         => $source['ip'] ?? null,
                'user_agent'         => $this->text($source['agent'] ?? null, 500),
            ])];
        });

        $this->tell($workspace, $invoice, $report);

        return 'Thank you: we will confirm your payment once it reaches us.';
    }

    /**
     * Send Payment Link: the invoice of recurring invoice $id - issued, with
     * something to pay - its link e-mailed to its customer, made where it has
     * none. Returns the link, its address and where it went.
     *
     * @return array{link: DocumentLink, url: string, to: string}
     */
    public function send(Workspace $workspace, User $user, int $id): array
    {
        $period  = $this->periods->findFor($workspace, $id, $this->access->locations()) ?? abort(404, 'Recurring invoice not found.');
        $invoice = $period->invoice;

        if (! $invoice || ! $this->payable($invoice)) {
            $this->refuse('Only an issued invoice with something left to pay has a payment link to send.');
        }

        $contact = $invoice->contact;

        if (! filled($contact?->email)) {
            $this->refuse("{$contact?->name} has no e-mail address: add one to their contact first.");
        }

        $link = $this->documentLinks->ensure($workspace, $invoice, $user);
        $url  = $this->documentLinks->url($link);

        $this->mail->link($workspace, $invoice, $url, $this->dueWords($workspace, $invoice));

        ActivityLogService::record('updated', "E-mailed {$contact->name} a payment link for invoice {$invoice->number}", $invoice, ['source' => 'api']);

        return ['link' => $link, 'url' => $url, 'to' => $contact->email];
    }

    /** Whether $invoice takes a payment through its link: a subscription's, issued, with something to pay. */
    public function payable(SalesDocument $invoice): bool
    {
        return $invoice->type === DocumentType::Invoice && $invoice->status === SalesDocumentStatus::Issued
            && bccomp((string) $invoice->balance_due, '0', 2) > 0 && $this->reports->billsSubscription($invoice);
    }

    /** "Due on 01 Jan 2027", or overdue - past its due day on the business's day, as Sales says. */
    public function dueWords(Workspace $workspace, SalesDocument $invoice): ?string
    {
        $due = substr((string) $invoice->due_date, 0, 10);

        if ($due === '') {
            return null;
        }

        $day = $this->mail->day($workspace, $due);

        return $due < $this->calendar->today($workspace)->toDateString() ? "overdue: it was due on {$day}" : "due on {$day}";
    }

    /** The accounts its page shows - as its PDF prints them - with their ids. */
    private function accounts(Workspace $workspace, SalesDocument $invoice): array
    {
        return $this->paymentDetails->choices($workspace, $invoice->currency, $invoice->location_id);
    }

    /** In the Activity Log as the customer's doing, and told to those who may record payments at its location. */
    private function tell(Workspace $workspace, SalesDocument $invoice, CustomerSubscriptionPaymentReport $report): void
    {
        $customer = $invoice->contact?->name ?? 'The customer';
        $paid     = "{$this->mail->money($report->currency, $report->amount)} on {$this->mail->day($workspace, $report->paid_on->toDateString())}, into {$report->into()}"
            .($report->reference ? ", reference {$report->reference}" : '');

        ActivityLogService::recordCustomer($workspace, 'updated', "{$customer} reported paying invoice {$invoice->number} through its link: {$paid}".($report->name ? " (as {$report->name})" : ''), $invoice, [
            'source' => 'customer_link', 'payment_report' => $report->id,
        ]);

        $subscription = $this->reports->subscriptionsOf($invoice)->first();

        $this->notifier->send($workspace, $this->audience->withPermission($workspace, 'sales.payments.record', $invoice->location_id), new Notice(
            trigger: 'subscriptions.payment_reported',
            key: "subscriptions.payment_reported:{$report->id}",
            title: Str::ucfirst("{$customer} reported paying invoice {$invoice->number}"),
            body: Str::ucfirst("{$paid}. Record it once it reaches you, or mark it not received."),
            link: $subscription ? "/subscriptions/{$subscription->id}" : '/subscriptions/invoices',
            subject: $invoice,
            email: true,
        ));
    }

    /** Whether $workspace has Subscriptions on, to check a payment reported. */
    private function on(Workspace $workspace): bool
    {
        return WorkspaceApps::for($workspace)->has('subscriptions');
    }

    /** Back to the page, its payment form saying what is wrong. */
    private function wrong(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message])->errorBag('payment')->redirectTo(strtok(url()->previous(), '#').'#pay');
    }

    private function text(?string $value, int $limit): ?string
    {
        return Str::limit(trim((string) $value), $limit, '') ?: null;
    }
}
