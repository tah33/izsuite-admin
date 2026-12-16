<?php

namespace App\Repositories\User;

use App\Enums\DocumentType;
use App\Enums\SalesDocumentStatus;
use App\Models\User\CustomerPlan;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionChange;
use App\Models\User\CustomerSubscriptionPause;
use App\Models\User\SalesDocumentLine;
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
