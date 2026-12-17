<?php

namespace App\Repositories\User;

use App\Enums\DocumentType;
use App\Enums\SalesDocumentStatus;
use App\Models\User\Workspace;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A dynamic audience's rules on what its contacts did (Doc 21 Phase B3a -
 * see AudienceFilters): their purchases - issued invoices, whatever app made
 * them, less the credit notes issued - and their subscriptions. A sale counts
 * for the contact it belongs to now: its own, or, merged since, the one it
 * was merged into, through up to three merges.
 */
class AudienceActivityRepository
{
    /** The contact a document's contact is now: itself, or what it was merged into, through up to three merges. */
    private const OWNER = 'COALESCE(m3.id, m2.id, m1.id, dc.id)';

    public function __construct(private CustomerSubscriptionRepository $subscriptions) {}

    /** $query - on contacts - narrowed to those meeting $filters' rules on purchases and subscriptions, as of $today. */
    public function apply(Builder|EloquentBuilder $query, Workspace $workspace, array $filters, string $today): void
    {
        // The period the purchase rules count: the last purchase_days days - that day N days back to today - else ever.
        $since = isset($filters['purchase_days']) ? $this->daysBack($today, (int) $filters['purchase_days']) : null;

        // How many purchases: invoices - a deposit's not counted, the order's own invoice is.
        if (isset($filters['purchases_min'])) {
            $query->whereIn('contacts.id', $this->owners($this->counted($workspace, $since)->havingRaw('COUNT(*) >= ?', [$filters['purchases_min']])));
        }
        if (isset($filters['purchases_max'])) {
            $query->whereNotIn('contacts.id', $this->owners($this->counted($workspace, $since)->havingRaw('COUNT(*) > ?', [$filters['purchases_max']])));
        }

        // What they spent: the invoices' net less the credit notes', in the base currency, each at its own rate - the
        // amount cast as the column is, so SQLite compares it as a number, not as the text it is bound as.
        $spent = 'SUM(CASE WHEN d.type = ? THEN -d.base_net_total ELSE d.base_net_total END)';
        if (isset($filters['spent_min'])) {
            $query->whereIn('contacts.id', $this->owners($this->net($workspace, $since)->havingRaw("{$spent} >= CAST(? AS DECIMAL(15,2))", [DocumentType::CreditNote->value, $filters['spent_min']])));
        }
        if (isset($filters['spent_max'])) {
            $query->whereNotIn('contacts.id', $this->owners($this->net($workspace, $since)->havingRaw("{$spent} > CAST(? AS DECIMAL(15,2))", [DocumentType::CreditNote->value, $filters['spent_max']])));
        }

        // What they bought: an item, or one in a category or of a brand - as the item is now.
        foreach (['bought_item_ids' => 'l.item_id', 'bought_category_ids' => 'i.category_id', 'bought_brand_ids' => 'i.brand_id'] as $key => $column) {
            if ($ids = $filters[$key] ?? []) {
                $lines = $this->invoices($workspace, $since)->join('sales_document_lines as l', 'l.sales_document_id', '=', 'd.id');
                if ($column !== 'l.item_id') {
                    $lines->join('items as i', 'i.id', '=', 'l.item_id');
                }
                $query->whereIn('contacts.id', $lines->whereIn($column, $ids)->selectRaw(self::OWNER));
            }
        }

        // Where they bought: the app that made the invoice - Sales, the POS, the online store or Subscriptions.
        if ($sources = $filters['bought_through'] ?? []) {
            $apps = DB::table('apps')->whereIn('family_key', $sources)->select('id');
            $query->whereIn('contacts.id', $this->invoices($workspace, $since)
                ->where(fn (Builder $made) => $made->whereIn('d.source_app_id', $apps)
                    // An invoice whose app is gone counts as Sales'.
                    ->when(in_array('sales', $sources, true), fn (Builder $made) => $made->orWhereNull('d.source_app_id')))
                ->selectRaw(self::OWNER));
        }

        // When they last bought: in the last N days, more than N days ago, or never - whatever the period above.
        if ($last = $filters['last_purchase'] ?? null) {
            $ever   = fn () => $this->invoices($workspace, null)->selectRaw(self::OWNER);
            $recent = fn () => $this->invoices($workspace, $this->daysBack($today, (int) ($filters['last_purchase_days'] ?? 0)))->selectRaw(self::OWNER);
            match ($last) {
                'within' => $query->whereIn('contacts.id', $recent()),
                'over'   => $query->whereIn('contacts.id', $ever())->whereNotIn('contacts.id', $recent()),
                default  => $query->whereNotIn('contacts.id', $ever()),
            };
        }

        // A subscription - not a draft - on one of the plans, in one of the statuses, as the Subscriptions app shows them.
        $plans    = $filters['subscription_plan_ids'] ?? [];
        $statuses = $filters['subscription_statuses'] ?? [];
        if ($plans !== [] || $statuses !== []) {
            $query->whereIn('contacts.id', $this->subscriptions->holders($workspace, $plans, $statuses));
        }
    }

    /** The date $days days before $today: the last N days run from it to today. */
    private function daysBack(string $today, int $days): string
    {
        return Carbon::parse($today)->subDays($days)->toDateString();
    }

    /**
     * The contacts - their ids - $grouped keeps, read from a table of their
     * own: in a grouped IN MySQL adds the contact to the HAVING, which
     * ONLY_FULL_GROUP_BY then refuses; a derived table it works out once.
     */
    private function owners(Builder $grouped): Builder
    {
        return DB::query()->fromSub($grouped, 'owners')->select('owners.owner');
    }

    /** The contacts' invoices counted as purchases, by contact. */
    private function counted(Workspace $workspace, ?string $since): Builder
    {
        return $this->invoices($workspace, $since)->where('d.is_deposit', false)->groupByRaw(self::OWNER)->selectRaw(self::OWNER.' as owner');
    }

    /** The contacts' invoices and credit notes, by contact, for what they spent. */
    private function net(Workspace $workspace, ?string $since): Builder
    {
        return $this->issued($workspace, [DocumentType::Invoice->value, DocumentType::CreditNote->value], $since)->groupByRaw(self::OWNER)->selectRaw(self::OWNER.' as owner');
    }

    private function invoices(Workspace $workspace, ?string $since): Builder
    {
        return $this->issued($workspace, [DocumentType::Invoice->value], $since);
    }

    /** The business's issued documents of $types, dated from $since - ever, when null - with the contact each belongs to now. */
    private function issued(Workspace $workspace, array $types, ?string $since): Builder
    {
        return DB::table('sales_documents as d')
            ->join('contacts as dc', 'dc.id', '=', 'd.contact_id')
            ->leftJoin('contacts as m1', 'm1.id', '=', 'dc.merged_into_id')
            ->leftJoin('contacts as m2', 'm2.id', '=', 'm1.merged_into_id')
            ->leftJoin('contacts as m3', 'm3.id', '=', 'm2.merged_into_id')
            ->where('d.workspace_id', $workspace->id)
            ->whereIn('d.type', $types)
            ->where('d.status', SalesDocumentStatus::Issued->value)
            ->when($since !== null, fn (Builder $query) => $query->where('d.document_date', '>=', $since));
    }
}
