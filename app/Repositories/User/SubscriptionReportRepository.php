<?php

namespace App\Repositories\User;

use App\Enums\DocumentType;
use App\Enums\SalesDocumentStatus;
use App\Models\User\CustomerPlan;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionChange;
use App\Models\User\CustomerSubscriptionEvent;
use App\Models\User\CustomerSubscriptionPause;
use App\Models\User\CustomerSubscriptionPaymentReport;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\DocumentEmail;
use App\Models\User\SalesDocument;
use App\Models\User\SalesDocumentLine;
use App\Models\User\SalesPayment;
use App\Models\User\Workspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What Subscriptions' reports read (Doc 20 section 20.35 - Phase J1): the
 * business's subscriptions as they stand now, and as they were made active
 * and ended between two moments - at the user's locations, narrowed to a
 * location or plan; the invoices the Subscriptions app made, issued and
 * dated between two business days, and the issued credit notes of those
 * invoices - each dated as its own - at the user's locations, narrowed to a
 * location; and the lines of both, each with the plan it was billed on.
 * Phase J3a adds every invoice the app made - drafts and void ones too -
 * and those unpaid, the billing periods each bills, their e-mails, the
 * periods missed or failed, and the subscriptions Past Due or suspended.
 * Phase J3b adds the payments that failed - reversed as failed, or
 * reported and not received - the app's credit notes and what made them,
 * the pauses begun or in force, and the usage recorded and charged.
 */
class SubscriptionReportRepository
{
    /** What a subscription's MRR is worked out from, and what a report says of it. */
    private const SUBSCRIPTION = [
        'customer_subscriptions.id', 'customer_subscriptions.number', 'customer_subscriptions.currency', 'customer_subscriptions.amount',
        'customer_subscriptions.interval_unit', 'customer_subscriptions.interval_count', 'customer_subscriptions.customer_plan_id',
        'customer_subscriptions.contact_id', 'customer_subscriptions.location_id',
        'customer_plans.name as plan_name', 'customer_plans.code as plan_code', 'contacts.name as contact_name', 'locations.name as location_name',
    ];

    /** What a report says of an invoice or credit note: its customer, location and base totals. */
    private const DOCUMENT = [
        'documents.id', 'documents.number', 'documents.document_date', 'documents.contact_id', 'contacts.name as contact_name',
        'documents.location_id', 'locations.name as location_name', 'documents.base_net_total', 'documents.base_tax_total', 'documents.base_grand_total',
    ];

    /** What a report says of an invoice of the app's: its customer, and what is left to pay and at which rate (Doc 20 Phase J3a). */
    private const INVOICE = [
        'documents.id', 'documents.number', 'documents.currency', 'documents.exchange_rate', 'documents.balance_due', 'documents.contact_id', 'contacts.name as contact_name',
    ];

    /** What a report says of an invoice a payment failed for: its customer, how it stands, and what is left to pay and at which rate (Doc 20 Phase J3b). */
    private const PAID = [
        'documents.id', 'documents.number', 'documents.status', 'documents.payment_status', 'documents.currency', 'documents.exchange_rate', 'documents.balance_due',
        'documents.contact_id', 'contacts.name as contact_name',
    ];

    /** What SalesFigures::lineNet() needs of a line, and the charge it bills. */
    private const LINE = [
        'sales_document_lines.id', 'sales_document_lines.amount', 'sales_document_lines.tax_amount', 'sales_document_lines.sales_document_id',
        'sales_documents.subtotal', 'sales_documents.discount_total', 'sales_documents.price_tax_mode', 'sales_documents.exchange_rate',
    ];

    /** Running and billed: active - Past Due among them - or their cancellation to come. */
    private const RUNNING = [CustomerSubscription::ACTIVE, CustomerSubscription::CANCELLATION_SCHEDULED];

    /** The subscriptions billed now, as Phase I1 counts them: running, or paused with their billing going on - not suspended. */
    public function billing(Workspace $workspace, array $filters): Collection
    {
        return $this->billed($this->subscriptions($workspace, $filters))->orderBy('customer_subscriptions.id')->get(self::SUBSCRIPTION);
    }

    /** billing()'s, as the schedule steps them - for the billing forecast - each with its plan and customer. */
    public function forecastable(Workspace $workspace, array $filters): EloquentCollection
    {
        return $this->billed($this->narrowed(CustomerSubscription::query(), $workspace, $filters))
            ->with(['plan:id,name,code', 'contact:id,name', 'anchors', 'planAnchors', 'stoppedPauses', 'pause'])
            ->orderBy('customer_subscriptions.id')
            ->get();
    }

    /** Those made active from $from to $to - by hand, or as their trial ended - each with when. */
    public function activated(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, array $filters): Collection
    {
        return $this->subscriptions($workspace, $filters)
            ->whereBetween('customer_subscriptions.activated_at', [$from, $to])
            ->orderBy('customer_subscriptions.activated_at')
            ->get([...self::SUBSCRIPTION, 'customer_subscriptions.activated_at as happened_at']);
    }

    /** Those that ended from $from to $to - cancelled or expired - having been active: a trial ended without it is not churn. */
    public function ended(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, array $filters): Collection
    {
        return $this->subscriptions($workspace, $filters)
            ->whereIn('customer_subscriptions.status', [CustomerSubscription::CANCELLED, CustomerSubscription::EXPIRED])
            ->whereNotNull('customer_subscriptions.activated_at')
            ->whereBetween('customer_subscriptions.ended_at', [$from, $to])
            ->orderBy('customer_subscriptions.ended_at')
            ->get([...self::SUBSCRIPTION, 'customer_subscriptions.ended_at as happened_at']);
    }

    /** Every one of its subscriptions, of any status, with its status and dunning (Doc 20 Phase J2a). */
    public function standing(Workspace $workspace, array $filters): Collection
    {
        return $this->narrowed(DB::table('customer_subscriptions'), $workspace, $filters)
            ->get(['customer_subscriptions.id', 'customer_subscriptions.status', 'customer_subscriptions.dunning']);
    }

    /** As activated(), with where each came from: its online order, the quotation or sales order it was made from, its opportunity, how it was made active. */
    public function made(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, array $filters): Collection
    {
        return $this->subscriptions($workspace, $filters)
            ->leftJoin('sales_documents as sources', 'sources.id', '=', 'customer_subscriptions.source_document_id')
            ->whereBetween('customer_subscriptions.activated_at', [$from, $to])
            ->orderBy('customer_subscriptions.activated_at')
            ->get([
                ...self::SUBSCRIPTION, 'customer_subscriptions.activated_at as happened_at', 'customer_subscriptions.activation_source',
                'customer_subscriptions.ecommerce_order_id', 'customer_subscriptions.opportunity_id', 'sources.type as source_type',
            ]);
    }

    /** Those cancelled from $from to $to, having been active, in the order they ended: who asked and when, why, and the credit note of their unused days. */
    public function cancelled(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, array $filters): Collection
    {
        return $this->subscriptions($workspace, $filters)
            ->leftJoin('sales_documents as credits', 'credits.id', '=', 'customer_subscriptions.cancel_credit_note_id')
            ->where('customer_subscriptions.status', CustomerSubscription::CANCELLED)
            ->whereNotNull('customer_subscriptions.activated_at')
            ->whereBetween('customer_subscriptions.ended_at', [$from, $to])
            ->orderBy('customer_subscriptions.ended_at')
            ->orderBy('customer_subscriptions.id')
            ->get([
                ...self::SUBSCRIPTION, 'customer_subscriptions.activated_at', 'customer_subscriptions.ended_at', 'customer_subscriptions.cancel_scheduled_at',
                'customer_subscriptions.cancel_requested_by', 'customer_subscriptions.cancel_from_portal', 'customer_subscriptions.cancel_reason', 'credits.number as credit_number',
            ]);
    }

    /** Those made active by $to and not ended before $from: when each was made active and ended (Doc 20 Phase J2b). */
    public function lifetimes(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, array $filters): Collection
    {
        return $this->subscriptions($workspace, $filters)
            ->whereNotNull('customer_subscriptions.activated_at')
            ->where('customer_subscriptions.activated_at', '<=', $to)
            ->where(fn ($query) => $query->whereNull('customer_subscriptions.ended_at')->orWhere('customer_subscriptions.ended_at', '>=', $from))
            ->get([...self::SUBSCRIPTION, 'customer_subscriptions.status', 'customer_subscriptions.activated_at', 'customer_subscriptions.ended_at']);
    }

    /** Those whose trial began from $from to $to, and how it went. */
    public function trials(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, array $filters): Collection
    {
        return $this->subscriptions($workspace, $filters)
            ->whereBetween('customer_subscriptions.trial_started_at', [$from, $to])
            ->orderBy('customer_subscriptions.trial_started_at')
            ->get([...self::SUBSCRIPTION, 'customer_subscriptions.status', 'customer_subscriptions.trial_started_at as happened_at', 'customer_subscriptions.activated_at']);
    }

    /**
     * The plan changes applied with their days from $from to $to: the plans changed from and to, each period's charges before and
     * after, and the billing each side kept, where it changed; narrowed to a plan, a change from or to it.
     */
    public function planChanges(Workspace $workspace, string $from, string $to, array $filters): Collection
    {
        return $this->narrowed(DB::table('customer_subscription_changes as changes'), $workspace, [...$filters, 'customer_plan_id' => null])
            ->join('customer_subscriptions', 'customer_subscriptions.id', '=', 'changes.customer_subscription_id')
            ->leftJoin('customer_plans as from_plans', 'from_plans.id', '=', 'changes.from_plan_id')
            ->leftJoin('customer_plans as to_plans', 'to_plans.id', '=', 'changes.to_plan_id')
            ->where('changes.kind', CustomerSubscriptionChange::KIND_PLAN)
            ->where('changes.status', CustomerSubscriptionChange::APPLIED)
            ->whereBetween('changes.effective_on', [$from, $to])
            ->when($filters['customer_plan_id'] ?? null, fn ($query, $id) => $query->where(fn ($plan) => $plan->where('changes.from_plan_id', $id)->orWhere('changes.to_plan_id', $id)))
            ->orderBy('changes.effective_on')
            ->orderBy('changes.id')
            ->get([
                'changes.id', 'changes.direction', 'changes.from_amount', 'changes.to_amount', 'changes.from_plan_id', 'changes.to_plan_id',
                'changes.from_interval_unit', 'changes.from_interval_count', 'changes.to_interval_unit', 'changes.to_interval_count',
                'from_plans.name as from_name', 'from_plans.code as from_code', 'to_plans.name as to_name', 'to_plans.code as to_code',
                'customer_subscriptions.currency', 'customer_subscriptions.interval_unit', 'customer_subscriptions.interval_count',
            ]);
    }

    /** Those running or paused whose term ends - its next beginning, or its end - from $from to $to, the soonest first. */
    public function renewing(Workspace $workspace, string $from, string $to, array $filters): Collection
    {
        return $this->subscriptions($workspace, $filters)
            ->whereIn('customer_subscriptions.status', [...self::RUNNING, CustomerSubscription::PAUSED])
            ->whereBetween('customer_subscriptions.renews_on', [$from, $to])
            ->orderBy('customer_subscriptions.renews_on')
            ->orderBy('customer_subscriptions.id')
            ->get([
                ...self::SUBSCRIPTION, 'customer_subscriptions.status', 'customer_subscriptions.renews_on', 'customer_subscriptions.renewal', 'customer_subscriptions.renewal_price',
                'customer_subscriptions.term_number', 'customer_subscriptions.renewed_term', 'customer_subscriptions.cancels_on',
            ]);
    }

    /** Every invoice app $appId made dated $from to $to - a draft, issued or void - the earliest first (Doc 20 Phase J3a). */
    public function madeInvoices(Workspace $workspace, int $appId, string $from, string $to, array $filters): Collection
    {
        return $this->invoicesOf($workspace, $appId, $filters)
            ->whereBetween('documents.document_date', [$from, $to])
            ->orderBy('documents.document_date')
            ->orderBy('documents.id')
            ->get([...self::INVOICE, 'documents.document_date', 'documents.status', 'documents.base_grand_total']);
    }

    /** App $appId's issued invoices with something left to pay, as they stand. */
    public function unpaidInvoices(Workspace $workspace, int $appId, array $filters): Collection
    {
        return $this->invoicesOf($workspace, $appId, $filters)
            ->where('documents.status', SalesDocumentStatus::Issued->value)
            ->where('documents.balance_due', '>', 0)
            ->orderBy('documents.due_date')
            ->orderBy('documents.id')
            ->get([...self::INVOICE, 'documents.due_date']);
    }

    /** The billing periods invoices $ids bill, each with its invoice, its subscription and, a change's, the change's number. */
    public function invoicePeriods(Workspace $workspace, array $ids): Collection
    {
        return collect(array_chunk($ids, 1000))->flatMap(fn (array $chunk) => $this->withChange(
            DB::table('customer_subscription_periods as periods')
                ->join('customer_subscriptions', 'customer_subscriptions.id', '=', 'periods.customer_subscription_id')
                ->where('periods.workspace_id', $workspace->id)
                ->whereIn('periods.sales_document_id', $chunk)
                ->orderBy('periods.id'),
            ['periods.sales_document_id', 'periods.kind', 'periods.sequence', 'customer_subscriptions.id as subscription_id', 'customer_subscriptions.number'],
        ))->values();
    }

    /** Of invoices $ids, those e-mailed: an e-mail of the document sent, or on its way. */
    public function emailed(Workspace $workspace, array $ids): array
    {
        return collect(array_chunk($ids, 1000))
            ->flatMap(fn (array $chunk) => $this->emails($workspace, $chunk, DocumentEmail::DOCUMENT)->distinct()->pluck('emailable_id'))
            ->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /** @return array<int, int> of invoices $ids, how many payment reminders each was e-mailed - by hand or by the rules - by invoice */
    public function reminders(Workspace $workspace, array $ids): array
    {
        $sent = [];

        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach ($this->emails($workspace, $chunk, DocumentEmail::REMINDER)->groupBy('emailable_id')->get([DB::raw('emailable_id'), DB::raw('count(*) as sent')]) as $row) {
                $sent[(int) $row->emailable_id] = (int) $row->sent;
            }
        }

        return $sent;
    }

    /** The billing periods due to be invoiced $from to $to that failed, or were made after their day - missed and caught up - the earliest first. */
    public function invoicingIssues(Workspace $workspace, string $from, string $to, array $filters): Collection
    {
        return $this->withChange(
            $this->subscriptions($workspace, $filters)
                ->join('customer_subscription_periods as periods', 'periods.customer_subscription_id', '=', 'customer_subscriptions.id')
                ->leftJoin('sales_documents as invoices', 'invoices.id', '=', 'periods.sales_document_id')
                ->whereBetween('periods.bill_on', [$from, $to])
                ->where(fn ($issue) => $issue->where('periods.status', CustomerSubscriptionPeriod::FAILED)
                    ->orWhere(fn ($late) => $late->where('periods.status', CustomerSubscriptionPeriod::INVOICED)->where('periods.late', true)))
                ->orderBy('periods.bill_on')
                ->orderBy('periods.id'),
            [
                'customer_subscriptions.id', 'customer_subscriptions.number', 'contacts.name as contact_name', 'periods.kind', 'periods.sequence', 'periods.bill_on',
                'periods.invoiced_on', 'periods.status', 'periods.sent_as', 'periods.note', 'periods.attempts', 'invoices.id as invoice_id', 'invoices.number as invoice_number',
            ],
        );
    }

    /** Those Past Due or suspended today, the longest first. */
    public function dunned(Workspace $workspace, array $filters): Collection
    {
        return $this->subscriptions($workspace, $filters)
            ->whereNotNull('customer_subscriptions.dunning')
            ->whereIn('customer_subscriptions.status', [CustomerSubscription::ACTIVE, CustomerSubscription::PAUSED])
            ->orderBy('customer_subscriptions.past_due_on')
            ->orderBy('customer_subscriptions.id')
            ->get([...self::SUBSCRIPTION, 'customer_subscriptions.dunning', 'customer_subscriptions.past_due_on']);
    }

    /** Subscriptions $ids' issued invoices unpaid past their due day on $day: a row per subscription and invoice. */
    public function overdueOf(Workspace $workspace, array $ids, string $day): Collection
    {
        return DB::table('customer_subscription_periods as periods')
            ->join('sales_documents as invoices', 'invoices.id', '=', 'periods.sales_document_id')
            ->where('periods.workspace_id', $workspace->id)
            ->whereIn('periods.customer_subscription_id', $ids)
            ->where('invoices.type', DocumentType::Invoice->value)
            ->where('invoices.status', SalesDocumentStatus::Issued->value)
            ->where('invoices.balance_due', '>', 0)
            ->whereNotNull('invoices.due_date')
            ->where('invoices.due_date', '<', $day)
            ->distinct()
            ->orderBy('invoices.id')
            ->get(['periods.customer_subscription_id', 'invoices.id', 'invoices.balance_due', 'invoices.exchange_rate']);
    }

    /** @return array<int, string> of subscriptions $ids, the day each suspended now was suspended, by subscription */
    public function suspendedOn(Workspace $workspace, array $ids): array
    {
        return DB::table('customer_subscription_pauses')
            ->where('workspace_id', $workspace->id)
            ->whereIn('customer_subscription_id', $ids)
            ->where('access', CustomerSubscriptionPause::SUSPEND)
            ->whereNull('resumed_on')
            ->orderBy('id')
            ->pluck('paused_on', 'customer_subscription_id')
            ->map(fn ($day) => substr((string) $day, 0, 10))
            ->all();
    }

    /** The invoices app $appId made, issued and dated $from to $to. */
    public function invoices(Workspace $workspace, int $appId, string $from, string $to, array $filters): Collection
    {
        return $this->documents($workspace, $filters, DocumentType::Invoice, $from, $to)
            ->where('documents.source_app_id', $appId)
            ->orderBy('documents.id')
            ->get(self::DOCUMENT);
    }

    /** The issued credit notes of app $appId's invoices dated $from to $to - made by it, or in Sales. */
    public function credits(Workspace $workspace, int $appId, string $from, string $to, array $filters): Collection
    {
        return $this->documents($workspace, $filters, DocumentType::CreditNote, $from, $to)
            ->whereExists(fn (Builder $invoice) => $this->ofApp($invoice, 'documents.source_id', $appId))
            ->orderBy('documents.id')
            ->get(self::DOCUMENT);
    }

    /** The lines of invoices()' invoices, each with its charge and the subscription and plan its billing period was billed on. */
    public function invoiceLines(Workspace $workspace, int $appId, string $from, string $to, array $filters): Collection
    {
        return $this->lines($workspace, $filters, DocumentType::Invoice, $from, $to)
            ->where('sales_documents.source_app_id', $appId)
            ->leftJoin('customer_subscription_periods as periods', 'periods.id', '=', 'sales_document_lines.customer_subscription_period_id')
            ->leftJoin('customer_plans', 'customer_plans.id', '=', 'periods.customer_plan_id')
            ->orderBy('sales_document_lines.id')
            ->get([...self::LINE, 'sales_document_lines.customer_subscription_charge as charge', ...$this->billedOn()]);
    }

    /** The lines of credits()' credit notes alike - each with the billing period it credits: its own, else that of the invoice line it credits. */
    public function creditLines(Workspace $workspace, int $appId, string $from, string $to, array $filters): Collection
    {
        return $this->lines($workspace, $filters, DocumentType::CreditNote, $from, $to)
            ->whereExists(fn (Builder $invoice) => $this->ofApp($invoice, 'sales_documents.source_id', $appId))
            ->leftJoin('sales_document_lines as credited', 'credited.id', '=', 'sales_document_lines.source_line_id')
            ->leftJoin('customer_subscription_periods as periods', 'periods.id', '=', DB::raw('coalesce(sales_document_lines.customer_subscription_period_id, credited.customer_subscription_period_id)'))
            ->leftJoin('customer_plans', 'customer_plans.id', '=', 'periods.customer_plan_id')
            ->orderBy('sales_document_lines.id')
            ->get([...self::LINE, ...$this->billedOn()]);
    }

    /** The notes of the payment_failed events of days $from to $to naming a payment reversed as failed - "Payment RCT-00001 for invoice …" - with their days (Doc 20 Phase J3b). */
    public function failedPaymentNotes(Workspace $workspace, string $from, string $to): Collection
    {
        return $this->onDays(DB::table('customer_subscription_events'), 'effective_on', $from, $to)
            ->where('workspace_id', $workspace->id)
            ->where('event', CustomerSubscriptionEvent::PAYMENT_FAILED)
            ->where('note', 'like', 'Payment % for invoice %')
            ->orderBy('id')
            ->get(['note', 'effective_on']);
    }

    /** The payments numbered $numbers, reversed, each with its invoice - at the user's locations, narrowed to a location and to a plan the invoice bills. */
    public function reversedPayments(Workspace $workspace, array $numbers, array $filters): Collection
    {
        return $this->invoicesAt($workspace, $filters)
            ->join('sales_payments as payments', 'payments.sales_document_id', '=', 'documents.id')
            ->where('payments.workspace_id', $workspace->id)
            ->where('payments.kind', SalesPayment::PAYMENT)
            ->where('payments.status', SalesPayment::REVERSED)
            ->whereIn('payments.number', $numbers)
            ->orderBy('payments.reversed_at')
            ->orderBy('payments.id')
            ->get([...self::PAID, 'payments.number as receipt', 'payments.payment_date as paid_on', 'payments.applied_amount as amount', 'payments.reversal_reason as reason', 'payments.reversed_at as happened_at']);
    }

    /** The payments customers reported through invoices' links and were marked not received between moments $since and $until, each with its invoice - narrowed alike. */
    public function unreceivedPayments(Workspace $workspace, CarbonInterface $since, CarbonInterface $until, array $filters): Collection
    {
        return $this->invoicesAt($workspace, $filters)
            ->join('customer_subscription_payment_reports as reports', 'reports.sales_document_id', '=', 'documents.id')
            ->where('reports.workspace_id', $workspace->id)
            ->where('reports.status', CustomerSubscriptionPaymentReport::NOT_RECEIVED)
            ->whereBetween('reports.handled_at', [$since, $until])
            ->orderBy('reports.handled_at')
            ->orderBy('reports.id')
            ->get([...self::PAID, 'reports.paid_on', 'reports.amount', 'reports.reason', 'reports.handled_at as happened_at']);
    }

    /** credits()' credit notes, narrowed to a plan the invoice each credits bills: what each came to, and what became of it - applied, refunded or left as credit - in its own currency. */
    public function creditNotes(Workspace $workspace, int $appId, string $from, string $to, array $filters): Collection
    {
        return $this->documents($workspace, $filters, DocumentType::CreditNote, $from, $to)
            ->whereExists(fn (Builder $invoice) => $this->ofApp($invoice, 'documents.source_id', $appId))
            ->when($filters['customer_plan_id'] ?? null, fn ($query, $id) => $query->whereExists(fn (Builder $billed) => $billed->selectRaw('1')
                ->from('customer_subscription_periods as billed')->whereColumn('billed.sales_document_id', 'documents.source_id')->where('billed.customer_plan_id', $id)))
            ->orderBy('documents.document_date')
            ->orderBy('documents.id')
            ->get([...self::DOCUMENT, 'documents.currency', 'documents.exchange_rate', 'documents.applied_amount', 'documents.allocated_amount', 'documents.refunded_amount', 'documents.balance_due']);
    }

    /** What made each of credit notes $ids Subscriptions made - [id => [what, direction]]: a cancellation, a pause, or a change of its kind and direction. One made in Sales is not among them. */
    public function creditOrigins(Workspace $workspace, array $ids): array
    {
        $origins = [];

        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach (DB::table('customer_subscriptions')->where('workspace_id', $workspace->id)->whereIn('cancel_credit_note_id', $chunk)->pluck('cancel_credit_note_id') as $id) {
                $origins[(int) $id] = ['cancellation', null];
            }

            foreach (DB::table('customer_subscription_pauses')->where('workspace_id', $workspace->id)->whereIn('credit_note_id', $chunk)->pluck('credit_note_id') as $id) {
                $origins[(int) $id] = ['pause', null];
            }

            foreach (DB::table('customer_subscription_changes')->where('workspace_id', $workspace->id)->whereIn('credit_note_id', $chunk)->get(['credit_note_id', 'kind', 'direction']) as $change) {
                $origins[(int) $change->credit_note_id] = [$change->kind, $change->direction];
            }
        }

        return $origins;
    }

    /** The pauses begun on days $from to $to, and those in force today - their subscriptions paused - each with its subscription. */
    public function pauses(Workspace $workspace, string $from, string $to, array $filters): Collection
    {
        return $this->subscriptions($workspace, $filters)
            ->join('customer_subscription_pauses as pauses', 'pauses.customer_subscription_id', '=', 'customer_subscriptions.id')
            ->where(fn ($query) => $this->onDays($query, 'pauses.paused_on', $from, $to)
                ->orWhere(fn ($open) => $open->whereNull('pauses.resumed_on')->where('customer_subscriptions.status', CustomerSubscription::PAUSED)))
            ->orderBy('pauses.paused_on')
            ->orderBy('pauses.id')
            ->get([
                ...self::SUBSCRIPTION, 'customer_subscriptions.status', 'customer_subscriptions.ended_at',
                'pauses.paused_on', 'pauses.resumes_on', 'pauses.resumed_on', 'pauses.reason', 'pauses.billing', 'pauses.access',
            ]);
    }

    /** The usage recorded for days $from to $to, each with its metric, its subscription and customer, and how the billing period it was billed on stands - and that period's invoice. */
    public function usage(Workspace $workspace, string $from, string $to, array $filters): Collection
    {
        return $this->onDays($this->subscriptions($workspace, $filters), 'records.used_on', $from, $to)
            ->join('customer_usage_records as records', 'records.customer_subscription_id', '=', 'customer_subscriptions.id')
            ->join('customer_usage_metrics as metrics', 'metrics.id', '=', 'records.usage_metric_id')
            ->leftJoin('customer_subscription_periods as billed', 'billed.id', '=', 'records.billed_period_id')
            ->leftJoin('sales_documents as billed_invoices', 'billed_invoices.id', '=', 'billed.sales_document_id')
            ->orderBy('records.id')
            ->get([
                'records.quantity', 'records.status', 'records.usage_metric_id', 'metrics.name as metric_name', 'metrics.unit as metric_unit',
                'customer_subscriptions.id as subscription_id', 'customer_subscriptions.number', 'customer_subscriptions.contact_id', 'contacts.name as contact_name',
                'billed.status as billed_status', 'billed_invoices.id as invoice_id', 'billed_invoices.status as invoice_status',
            ]);
    }

    /** The usage charges on invoices()' invoices, narrowed to a plan they were billed on: each line's net, with the metric, subscription and customer it bills. */
    public function usageLines(Workspace $workspace, int $appId, string $from, string $to, array $filters): Collection
    {
        return $this->lines($workspace, $filters, DocumentType::Invoice, $from, $to)
            ->where('sales_documents.source_app_id', $appId)
            ->where('sales_document_lines.customer_subscription_charge', 'usage')
            ->leftJoin('customer_subscription_periods as periods', 'periods.id', '=', 'sales_document_lines.customer_subscription_period_id')
            ->leftJoin('customer_subscriptions', 'customer_subscriptions.id', '=', 'periods.customer_subscription_id')
            ->leftJoin('customer_subscription_lines as metered', 'metered.id', '=', 'sales_document_lines.customer_subscription_line_id')
            ->leftJoin('customer_usage_metrics as metrics', 'metrics.id', '=', 'metered.usage_metric_id')
            ->leftJoin('contacts', 'contacts.id', '=', 'sales_documents.contact_id')
            ->when($filters['customer_plan_id'] ?? null, fn ($query, $id) => $query->where('periods.customer_plan_id', $id))
            ->orderBy('sales_document_lines.id')
            ->get([
                ...self::LINE, 'metered.usage_metric_id', 'metrics.name as metric_name', 'metrics.unit as metric_unit',
                'customer_subscriptions.id as subscription_id', 'customer_subscriptions.number', 'sales_documents.contact_id', 'contacts.name as contact_name',
            ]);
    }

    /** The business's plans, by name - what a report can be narrowed to. */
    public function plans(Workspace $workspace): EloquentCollection
    {
        return CustomerPlan::query()->where('workspace_id', $workspace->id)->orderBy('name')->orderBy('id')->get(['id', 'name', 'code']);
    }

    /** The subscription and plan a line's billing period was billed on. */
    private function billedOn(): array
    {
        return ['periods.customer_subscription_id', 'periods.customer_plan_id', 'customer_plans.name as plan_name', 'customer_plans.code as plan_code'];
    }

    /** $query for an invoice - $column's - that app $appId made. */
    private function ofApp(Builder $query, string $column, int $appId): Builder
    {
        return $query->selectRaw('1')->from('sales_documents as invoices')->whereColumn('invoices.id', $column)->where('invoices.source_app_id', $appId);
    }

    /** App $appId's invoices, narrowed as invoicesAt() narrows them. */
    private function invoicesOf(Workspace $workspace, int $appId, array $filters): Builder
    {
        return $this->invoicesAt($workspace, $filters)
            ->where('documents.type', DocumentType::Invoice->value)
            ->where('documents.source_app_id', $appId);
    }

    /** The business's documents, at the user's locations - narrowed to a location, and to a plan one of their billing periods was billed on - with their customers. */
    private function invoicesAt(Workspace $workspace, array $filters): Builder
    {
        return DB::table('sales_documents as documents')
            ->leftJoin('contacts', 'contacts.id', '=', 'documents.contact_id')
            ->where('documents.workspace_id', $workspace->id)
            ->when(isset($filters['location_ids']), fn ($query) => $query->whereIn('documents.location_id', $filters['location_ids']))
            ->when($filters['location_id'] ?? null, fn ($query, $id) => $query->where('documents.location_id', $id))
            ->when($filters['customer_plan_id'] ?? null, fn ($query, $id) => $query->whereExists(fn (Builder $billed) => $billed->selectRaw('1')
                ->from('customer_subscription_periods as billed')->whereColumn('billed.sales_document_id', 'documents.id')->where('billed.customer_plan_id', $id)));
    }

    /** $query's $columns - billing periods' - each with the number of the change a change's period bills. */
    private function withChange(Builder $query, array $columns): Collection
    {
        return $query->select($columns)
            ->addSelect(['change_number' => DB::table('customer_subscription_changes as billed_changes')->selectRaw('min(billed_changes.number)')->whereColumn('billed_changes.billed_period_id', 'periods.id')])
            ->get();
    }

    /** Invoices $ids' e-mails of $kind - the document, or a payment reminder - sent or on their way. */
    private function emails(Workspace $workspace, array $ids, string $kind): Builder
    {
        return DB::table('document_emails')
            ->where('workspace_id', $workspace->id)
            ->where('emailable_type', (new SalesDocument)->getMorphClass())
            ->whereIn('emailable_id', $ids)
            ->where('kind', $kind)
            ->where('status', '!=', DocumentEmail::FAILED);
    }

    /** $query narrowed to the business's days $from to $to by $column - a day kept as a moment, as a day cast may keep it, its last day whole. */
    private function onDays(Builder $query, string $column, string $from, string $to): Builder
    {
        return $query->whereBetween($column, [$from, "{$to} 23:59:59"]);
    }

    /** The subscriptions narrowed, each with its plan, customer and location. */
    private function subscriptions(Workspace $workspace, array $filters): Builder
    {
        return $this->narrowed(DB::table('customer_subscriptions'), $workspace, $filters)
            ->leftJoin('customer_plans', 'customer_plans.id', '=', 'customer_subscriptions.customer_plan_id')
            ->leftJoin('contacts', 'contacts.id', '=', 'customer_subscriptions.contact_id')
            ->leftJoin('locations', 'locations.id', '=', 'customer_subscriptions.location_id');
    }

    /** $query of subscriptions those billed now. */
    private function billed(Builder|EloquentBuilder $query): Builder|EloquentBuilder
    {
        return $query->where(fn ($running) => $running->whereIn('customer_subscriptions.status', self::RUNNING)
            ->orWhere(fn ($paused) => $paused->where('customer_subscriptions.status', CustomerSubscription::PAUSED)
                ->where(fn ($dunning) => $dunning->whereNull('customer_subscriptions.dunning')->orWhere('customer_subscriptions.dunning', '!=', CustomerSubscription::SUSPENDED))
                ->whereExists(fn (Builder $pause) => $pause->selectRaw('1')->from('customer_subscription_pauses')
                    ->whereColumn('customer_subscription_pauses.customer_subscription_id', 'customer_subscriptions.id')
                    ->whereNull('customer_subscription_pauses.resumed_on')
                    ->where('customer_subscription_pauses.billing', CustomerSubscriptionPause::CONTINUE))));
    }

    /** $query of subscriptions narrowed to the business, the user's locations, and a location or plan asked for. */
    private function narrowed(Builder|EloquentBuilder $query, Workspace $workspace, array $filters): Builder|EloquentBuilder
    {
        return $query
            ->where('customer_subscriptions.workspace_id', $workspace->id)
            ->when(isset($filters['location_ids']), fn ($query) => $query->whereIn('customer_subscriptions.location_id', $filters['location_ids']))
            ->when($filters['location_id'] ?? null, fn ($query, $id) => $query->where('customer_subscriptions.location_id', $id))
            ->when($filters['customer_plan_id'] ?? null, fn ($query, $id) => $query->where('customer_subscriptions.customer_plan_id', $id));
    }

    /** The $type documents issued and dated $from to $to, at the user's locations and a location asked for. */
    private function documents(Workspace $workspace, array $filters, DocumentType $type, string $from, string $to): Builder
    {
        return DB::table('sales_documents as documents')
            ->leftJoin('contacts', 'contacts.id', '=', 'documents.contact_id')
            ->leftJoin('locations', 'locations.id', '=', 'documents.location_id')
            ->where('documents.workspace_id', $workspace->id)
            ->when(isset($filters['location_ids']), fn ($query) => $query->whereIn('documents.location_id', $filters['location_ids']))
            ->when($filters['location_id'] ?? null, fn ($query, $id) => $query->where('documents.location_id', $id))
            ->where('documents.type', $type->value)
            ->where('documents.status', SalesDocumentStatus::Issued->value)
            ->whereBetween('documents.document_date', [$from, $to]);
    }

    /** The lines of documents() alike. */
    private function lines(Workspace $workspace, array $filters, DocumentType $type, string $from, string $to): EloquentBuilder
    {
        return SalesDocumentLine::query()
            ->join('sales_documents', 'sales_documents.id', '=', 'sales_document_lines.sales_document_id')
            ->where('sales_documents.workspace_id', $workspace->id)
            ->when(isset($filters['location_ids']), fn ($query) => $query->whereIn('sales_documents.location_id', $filters['location_ids']))
            ->when($filters['location_id'] ?? null, fn ($query, $id) => $query->where('sales_documents.location_id', $id))
            ->where('sales_documents.type', $type->value)
            ->where('sales_documents.status', SalesDocumentStatus::Issued->value)
            ->whereBetween('sales_documents.document_date', [$from, $to]);
    }
}
