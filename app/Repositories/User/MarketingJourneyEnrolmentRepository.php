<?php

namespace App\Repositories\User;

use App\Enums\DocumentType;
use App\Enums\SalesDocumentStatus;
use App\Models\User\CustomerPlan;
use App\Models\User\CustomerSubscription;
use App\Models\User\EcommerceCart;
use App\Models\User\FeedbackRequest;
use App\Models\User\MarketingCampaignMessage;
use App\Models\User\MarketingJourney;
use App\Models\User\MarketingJourneyEnrolment;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Doc 21 Phase E1: contacts' times through journeys - the events that
 * enter them, the steps due, their leaving - and what a step's condition
 * looks at. Phase E3a: other apps' events - carts abandoned, trials ending,
 * terms renewing - and what each was about. Phase J5b: a sale made to a copy
 * since merged into a contact is one of theirs, though it stays the copy's.
 */
class MarketingJourneyEnrolmentRepository
{
    public const PER_PAGE = 25;

    /** The most events one run of a journey looks at, for each trigger. */
    public const EVENTS_PER_RUN = 1000;

    /**
     * New contacts of $journey's business added from $from to $until: each an
     * event, when it happened - none that entered it already.
     *
     * @return list<array{contact_id: int, key: string, at: CarbonImmutable}>
     */
    public function newContacts(MarketingJourney $journey, CarbonInterface $from, CarbonInterface $until): array
    {
        return $this->notEntered($this->reachable($journey), $journey, 'contacts.id', 'contact')
            ->whereBetween('contacts.created_at', [$from, $until])
            ->orderBy('contacts.created_at')
            ->orderBy('contacts.id')
            ->limit(self::EVENTS_PER_RUN)
            ->get(['contacts.id', 'contacts.created_at'])
            ->map(fn ($contact) => ['contact_id' => (int) $contact->id, 'key' => 'contact', 'at' => CarbonImmutable::parse($contact->created_at)])
            ->all();
    }

    /** The contacts of $journey's business first issued an invoice - their first purchase - from $from to $until: none that entered it already, or bought before as a copy. */
    public function firstPurchases(MarketingJourney $journey, CarbonInterface $from, CarbonInterface $until): array
    {
        return $this->notEntered($this->invoices($journey), $journey, 'sales_documents.contact_id', 'first_purchase')
            ->whereIn('contact_id', $this->invoices($journey)->select('contact_id')->whereBetween('issued_at', [$from, $until]))
            ->whereIn('contact_id', $this->reachable($journey)->select('contacts.id'))
            ->whereNotIn('contact_id', $this->boughtAsCopy($journey, '<', $from))
            ->groupBy('contact_id')
            ->havingRaw('MIN(issued_at) >= ?', [$from])
            ->selectRaw('contact_id, MIN(issued_at) as first_at')
            ->orderByRaw('MIN(issued_at)')
            ->limit(self::EVENTS_PER_RUN)
            ->get()
            ->map(fn ($row) => ['contact_id' => (int) $row->contact_id, 'key' => 'first_purchase', 'at' => CarbonImmutable::parse($row->first_at)])
            ->all();
    }

    /** The invoices issued to contacts of $journey's business from $from to $until: each a completed purchase. */
    public function completedPurchases(MarketingJourney $journey, CarbonInterface $from, CarbonInterface $until): array
    {
        return $this->invoices($journey)
            ->whereBetween('issued_at', [$from, $until])
            ->whereIn('contact_id', $this->reachable($journey)->select('contacts.id'))
            ->orderBy('issued_at')
            ->orderBy('id')
            ->limit(self::EVENTS_PER_RUN)
            ->get(['id', 'contact_id', 'issued_at'])
            ->map(fn ($invoice) => ['contact_id' => (int) $invoice->contact_id, 'key' => "invoice:{$invoice->id}", 'at' => CarbonImmutable::parse($invoice->issued_at)])
            ->all();
    }

    /**
     * Doc 21 Phase F3a: the loyalty members of $journey's business moved to a
     * tier - up or down, not out of every tier - from $from to $until, their
     * customer reachable: each change once.
     *
     * @return list<array{contact_id: int, key: string, at: CarbonImmutable}>
     */
    public function tierChanges(MarketingJourney $journey, CarbonInterface $from, CarbonInterface $until): array
    {
        return DB::table('loyalty_tier_changes')
            ->where('workspace_id', $journey->workspace_id)
            ->whereNotNull('to_tier_id')
            ->whereBetween('created_at', [$from, $until])
            ->whereIn('contact_id', $this->reachable($journey)->select('contacts.id'))
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(self::EVENTS_PER_RUN)
            ->get(['id', 'contact_id', 'created_at'])
            ->map(fn ($change) => ['contact_id' => (int) $change->contact_id, 'key' => "tier_change:{$change->id}", 'at' => CarbonImmutable::parse($change->created_at)])
            ->all();
    }

    /**
     * Doc 21 Phase I2a: the requests for feedback that reached contacts of
     * $journey's business - by hand, or from another journey - from $from to
     * $until, their contact reachable: each once, though it goes again.
     *
     * @return list<array{contact_id: int, key: string, subject_id: int, at: CarbonImmutable}>
     */
    public function feedbackRequests(MarketingJourney $journey, CarbonInterface $from, CarbonInterface $until): array
    {
        return DB::table('feedback_requests')
            ->where('workspace_id', $journey->workspace_id)
            ->whereIn('status', [FeedbackRequest::SENT, FeedbackRequest::ANSWERED])
            ->whereBetween('sent_at', [$from, $until])
            ->whereIn('contact_id', $this->reachable($journey)->select('contacts.id'))
            ->orderBy('sent_at')
            ->orderBy('id')
            ->limit(self::EVENTS_PER_RUN)
            ->get(['id', 'contact_id', 'sent_at'])
            ->map(fn ($request) => ['contact_id' => (int) $request->contact_id, 'key' => "feedback_request:{$request->id}", 'subject_id' => (int) $request->id, 'at' => CarbonImmutable::parse($request->sent_at)])
            ->all();
    }

    /**
     * The contacts of $journey's business whose birthday is $day - 29
     * February's on the 28th in other years - its start, $at, the event's
     * time: none that entered it on this year's already.
     */
    public function birthdays(MarketingJourney $journey, CarbonImmutable $day, CarbonImmutable $at): array
    {
        $leapDay = $day->month === 2 && $day->day === 28 && ! $day->isLeapYear();

        return $this->notEntered($this->reachable($journey), $journey, 'contacts.id', "birthday:{$day->year}")
            ->where('contacts.birthday_month', $day->month)
            ->where(fn (QueryBuilder $query) => $query->where('contacts.birthday_day', $day->day)->when($leapDay, fn (QueryBuilder $also) => $also->orWhere('contacts.birthday_day', 29)))
            ->orderBy('contacts.id')
            ->limit(self::EVENTS_PER_RUN)
            ->pluck('contacts.id')
            ->map(fn ($id) => ['contact_id' => (int) $id, 'key' => "birthday:{$day->year}", 'at' => $at])
            ->all();
    }

    /**
     * The contacts of $journey's business whose last purchase - the last
     * invoice issued to them - was from $from to $until: $days on, they had
     * gone that long without one, as a copy either. Each lapse an event of
     * its own.
     */
    public function lapsed(MarketingJourney $journey, CarbonInterface $from, CarbonInterface $until, int $days): array
    {
        return $this->invoices($journey)
            ->whereIn('contact_id', $this->invoices($journey)->select('contact_id')->whereBetween('issued_at', [$from, $until]))
            ->whereIn('contact_id', $this->reachable($journey)->select('contacts.id'))
            ->whereNotIn('contact_id', $this->boughtAsCopy($journey, '>', $until))
            ->groupBy('contact_id')
            ->havingRaw('MAX(issued_at) <= ?', [$until])
            ->selectRaw('contact_id, MAX(issued_at) as last_at')
            ->orderByRaw('MAX(issued_at)')
            ->limit(self::EVENTS_PER_RUN)
            ->get()
            ->map(function ($row) use ($days) {
                $last = CarbonImmutable::parse($row->last_at);

                return ['contact_id' => (int) $row->contact_id, 'key' => 'lapse:'.$last->toDateString(), 'at' => $last->addDays($days)];
            })
            ->all();
    }

    /**
     * Phase E3a: the carts of $journey's business found abandoned from $from
     * to $until, abandoned still, each entering its customer's contact - the
     * account's, else the business's first with its e-mail - where a journey
     * reaches them: each cart once.
     *
     * @return list<array{contact_id: int, key: string, subject_id: int, at: CarbonImmutable}>
     */
    public function abandonedCarts(MarketingJourney $journey, CarbonInterface $from, CarbonInterface $until): array
    {
        $byAccount = $this->reachable($journey, 'by_account')->select('by_account.id')->whereColumn('by_account.id', 'accounts.contact_id');
        $byEmail   = $this->reachable($journey, 'by_email')->selectRaw('MIN(by_email.id)')->whereRaw('LOWER(TRIM(by_email.email)) = carts.customer_email');

        $carts = DB::table('ecommerce_carts as carts')
            ->leftJoin('storefront_customers as accounts', 'accounts.id', '=', 'carts.storefront_customer_id')
            ->where('carts.workspace_id', $journey->workspace_id)
            ->where('carts.status', EcommerceCart::ABANDONED)
            ->whereBetween('carts.abandoned_at', [$from, $until])
            ->whereNotNull('carts.customer_email')
            ->whereNotExists(fn (QueryBuilder $entered) => $entered->selectRaw('1')->from('marketing_journey_enrolments as e')
                ->where('e.journey_id', $journey->id)->whereColumn('e.subject_id', 'carts.id'))
            ->select(['carts.id', 'carts.abandoned_at'])
            ->selectSub($byAccount, 'account_contact')
            ->selectSub($byEmail, 'email_contact');

        return DB::query()->fromSub($carts, 'found')
            ->where(fn (QueryBuilder $either) => $either->whereNotNull('account_contact')->orWhereNotNull('email_contact'))
            ->orderBy('abandoned_at')
            ->orderBy('id')
            ->limit(self::EVENTS_PER_RUN)
            ->get()
            ->map(fn ($cart) => [
                'contact_id' => (int) ($cart->account_contact ?? $cart->email_contact),
                'key'        => "cart:{$cart->id}",
                'subject_id' => (int) $cart->id,
                'at'         => CarbonImmutable::parse($cart->abandoned_at),
            ])
            ->all();
    }

    /**
     * Phase E3a: the subscriptions of $journey's business in their trial,
     * ending on $endsOn - each entering its customer - the day's start, $at,
     * the event's time: none that entered on that end already.
     */
    public function trialsEnding(MarketingJourney $journey, CarbonImmutable $endsOn, CarbonImmutable $at): array
    {
        return $this->subscriptionEvents($journey, 'trial:'.$endsOn->toDateString(), $at, fn (QueryBuilder $query) => $query
            ->where('subs.status', CustomerSubscription::TRIALING)
            ->whereDate('subs.trial_end_date', $endsOn->toDateString()));
    }

    /**
     * Phase E3a: the subscriptions of $journey's business whose term renews
     * on $renewsOn - by itself, or confirmed by hand - a term running, active
     * or paused; a fixed term's end renewing nothing, nor a cancellation's.
     */
    public function renewals(MarketingJourney $journey, CarbonImmutable $renewsOn, CarbonImmutable $at): array
    {
        return $this->subscriptionEvents($journey, 'renewal:'.$renewsOn->toDateString(), $at, fn (QueryBuilder $query) => $query
            ->whereNotNull('subs.term_periods')
            ->whereIn('subs.status', [CustomerSubscription::ACTIVE, CustomerSubscription::PAUSED])
            ->whereIn('subs.renewal', [CustomerPlan::RENEWAL_AUTOMATIC, CustomerPlan::RENEWAL_MANUAL])
            ->whereDate('subs.renews_on', $renewsOn->toDateString()));
    }

    /** Phase E3a: $workspaceId's cart $id - with what a journey's e-mail shows of it, when $shown - or none. */
    public function cart(int $workspaceId, int $id, bool $shown = false): ?EcommerceCart
    {
        return EcommerceCart::query()
            ->where('workspace_id', $workspaceId)
            ->when($shown, fn (Builder $query) => $query->with(['storefront', 'lines:id,ecommerce_cart_id,catalog_product_id,quantity,unit_price', 'lines.product:id,title']))
            ->find($id);
    }

    /** Phase E3a: $workspaceId's subscription $id, with its plan's name - or none. */
    public function subscription(int $workspaceId, int $id): ?CustomerSubscription
    {
        return CustomerSubscription::query()->where('workspace_id', $workspaceId)->with('plan:id,name')->find($id);
    }

    /** Phase E3a: $workspaceId's carts $ids, as a journey's contacts are listed with them, by id. */
    public function cartsListed(int $workspaceId, array $ids): Collection
    {
        return EcommerceCart::query()->where('workspace_id', $workspaceId)->whereIn('id', $ids)->get(['id', 'currency', 'grand_total'])->keyBy('id');
    }

    /** Phase E3a: $workspaceId's subscriptions $ids, as a journey's contacts are listed with them, by id. */
    public function subscriptionsListed(int $workspaceId, array $ids): Collection
    {
        return CustomerSubscription::query()->where('workspace_id', $workspaceId)->whereIn('id', $ids)->get(['id', 'number'])->keyBy('id');
    }

    /** $journey's enrolments of contacts $contactIds: what each is, and whether still in it. */
    public function ofContacts(MarketingJourney $journey, array $contactIds): Collection
    {
        return MarketingJourneyEnrolment::query()
            ->where('journey_id', $journey->id)
            ->whereIn('contact_id', $contactIds)
            ->get(['contact_id', 'event_key', 'status']);
    }

    /** $rows entered, one event once whatever runs at the same time: how many were. */
    public function enter(array $rows): int
    {
        return $rows === [] ? 0 : MarketingJourneyEnrolment::query()->insertOrIgnore($rows);
    }

    /** $journey's enrolments whose step is due, the longest waiting first, with their contacts. */
    public function due(MarketingJourney $journey, int $limit): Collection
    {
        return MarketingJourneyEnrolment::query()
            ->where('journey_id', $journey->id)
            ->where('status', MarketingJourneyEnrolment::ACTIVE)
            ->where('next_run_at', '<=', now())
            ->with('contact')
            ->orderBy('next_run_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    /** Whether any of $journey's enrolments is due. */
    public function hasDue(MarketingJourney $journey): bool
    {
        return MarketingJourneyEnrolment::query()->where('journey_id', $journey->id)->where('status', MarketingJourneyEnrolment::ACTIVE)->where('next_run_at', '<=', now())->exists();
    }

    public function update(MarketingJourneyEnrolment $enrolment, array $data): void
    {
        $enrolment->update($data);
    }

    /** Those in $journey still, made to leave it for $reason: how many. */
    public function exitAll(MarketingJourney $journey, string $reason): int
    {
        return MarketingJourneyEnrolment::query()->where('journey_id', $journey->id)->where('status', MarketingJourneyEnrolment::ACTIVE)->update($this->left($reason));
    }

    /** Contacts $contactIds of $workspaceId made to leave every journey they are in, for $reason: how many times. */
    public function exitContacts(int $workspaceId, array $contactIds, string $reason): int
    {
        if ($contactIds === []) {
            return 0;
        }

        return MarketingJourneyEnrolment::query()->where('workspace_id', $workspaceId)->whereIn('contact_id', $contactIds)->where('status', MarketingJourneyEnrolment::ACTIVE)->update($this->left($reason));
    }

    /** The ids of $workspaceId's contacts whose e-mail address is $address. */
    public function contactsWithAddress(int $workspaceId, string $address): array
    {
        return DB::table('contacts')->where('workspace_id', $workspaceId)->whereRaw('LOWER(TRIM(email)) = ?', [$address])->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** A page of $journey's enrolments, the latest entered first: with $filters' status, and contacts whose name or e-mail has its search. */
    public function page(MarketingJourney $journey, array $filters, int $page): LengthAwarePaginator
    {
        $search = filled($filters['search'] ?? null) ? '%'.addcslashes(trim($filters['search']), '%_\\').'%' : null;

        return MarketingJourneyEnrolment::query()
            ->where('journey_id', $journey->id)
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
            ->when($search, fn (Builder $query) => $query->whereHas('contact', fn (Builder $contact) => $contact->where(fn (Builder $either) => $either->where('name', 'like', $search)->orWhere('email', 'like', $search))))
            ->with(['contact:id,name,email', 'coupon:id,code'])
            ->orderByDesc('entered_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);
    }

    /** The e-mail of campaign $campaignId to $address for enrolment $enrolmentId, if taken. */
    public function email(int $campaignId, string $address, int $enrolmentId): ?MarketingCampaignMessage
    {
        return MarketingCampaignMessage::query()->where('campaign_id', $campaignId)->where('address', $address)->where('journey_enrolment_id', $enrolmentId)->first();
    }

    /** A journey's e-mail taken: Queued, or Skipped - or, taken meanwhile, the one there. */
    public function takeEmail(array $row): MarketingCampaignMessage
    {
        MarketingCampaignMessage::query()->insertOrIgnore([[...$row, 'created_at' => now(), 'updated_at' => now()]]);

        return $this->email($row['campaign_id'], $row['address'], $row['journey_enrolment_id']);
    }

    /** The last e-mail taken for enrolment $enrolmentId, if any. */
    public function lastEmail(int $enrolmentId): ?MarketingCampaignMessage
    {
        return MarketingCampaignMessage::query()->where('journey_enrolment_id', $enrolmentId)->orderByDesc('id')->first();
    }

    /** Whether message $messageId has an engagement of $types. */
    public function engaged(int $messageId, array $types): bool
    {
        return DB::table('marketing_engagements')->where('message_id', $messageId)->whereIn('type', $types)->exists();
    }

    /** Whether contact $contactId of $workspaceId - or a copy merged into them - was issued an invoice after $since. */
    public function purchasedSince(int $workspaceId, int $contactId, CarbonInterface $since): bool
    {
        return $this->issued($workspaceId)->whereIn('contact_id', ContactRepository::withMerged($contactId))->where('issued_at', '>', $since)->exists();
    }

    /** Doc 21 Phase I2a: contact $contactId's first purchase - the first invoice issued to them. */
    public function firstInvoice(int $workspaceId, int $contactId): ?int
    {
        return $this->issued($workspaceId)->where('contact_id', $contactId)->orderBy('issued_at')->orderBy('id')->value('id');
    }

    /** Whether contact $contactId is in customer group $groupId. */
    public function inGroup(int $groupId, int $contactId): bool
    {
        return DB::table('customer_group_contacts')->where('customer_group_id', $groupId)->where('contact_id', $contactId)->exists();
    }

    /** $query without the contacts in $column that event $key entered into $journey already. */
    private function notEntered(QueryBuilder $query, MarketingJourney $journey, string $column, string $key): QueryBuilder
    {
        return $query->whereNotExists(fn (QueryBuilder $entered) => $entered->selectRaw('1')->from('marketing_journey_enrolments as e')
            ->where('e.journey_id', $journey->id)->whereColumn('e.contact_id', $column)->where('e.event_key', $key));
    }

    /** $journey's business's contacts a journey can reach - active, not merged away, with an e-mail address - as $as. */
    private function reachable(MarketingJourney $journey, string $as = 'contacts'): QueryBuilder
    {
        return DB::table($as === 'contacts' ? 'contacts' : "contacts as {$as}")
            ->where("{$as}.workspace_id", $journey->workspace_id)
            ->where("{$as}.is_active", true)
            ->whereNull("{$as}.merged_into_id")
            ->whereRaw("TRIM(COALESCE({$as}.email, '')) <> ''");
    }

    /** Phase E3a: the subscriptions $which picks of $journey's business, each its customer's event $key at $at - their customer reachable - none it entered on $key already. */
    private function subscriptionEvents(MarketingJourney $journey, string $key, CarbonImmutable $at, Closure $which): array
    {
        return $which(DB::table('customer_subscriptions as subs'))
            ->where('subs.workspace_id', $journey->workspace_id)
            ->whereIn('subs.contact_id', $this->reachable($journey)->select('contacts.id'))
            ->whereNotExists(fn (QueryBuilder $entered) => $entered->selectRaw('1')->from('marketing_journey_enrolments as e')
                ->where('e.journey_id', $journey->id)->whereColumn('e.subject_id', 'subs.id')->where('e.event_key', $key))
            ->orderBy('subs.id')
            ->limit(self::EVENTS_PER_RUN)
            ->get(['subs.id', 'subs.contact_id'])
            ->map(fn ($subscription) => ['contact_id' => (int) $subscription->contact_id, 'key' => $key, 'subject_id' => (int) $subscription->id, 'at' => $at])
            ->all();
    }

    /** The contacts of $journey's business a copy of whom, since merged into them - straight, or through another - was issued an invoice $operator $at. */
    private function boughtAsCopy(MarketingJourney $journey, string $operator, CarbonInterface $at): QueryBuilder
    {
        return DB::table('sales_documents as d')
            ->join('contacts as copy', 'copy.id', '=', 'd.contact_id')
            ->join('contacts as m1', 'm1.id', '=', 'copy.merged_into_id')
            ->leftJoin('contacts as m2', 'm2.id', '=', 'm1.merged_into_id')
            ->leftJoin('contacts as m3', 'm3.id', '=', 'm2.merged_into_id')
            ->where('d.workspace_id', $journey->workspace_id)
            ->where('d.type', DocumentType::Invoice->value)
            ->where('d.status', SalesDocumentStatus::Issued->value)
            ->where('d.issued_at', $operator, $at)
            ->selectRaw('COALESCE(m3.id, m2.id, m1.id)');
    }

    /** $journey's business's invoices issued to a contact. */
    private function invoices(MarketingJourney $journey): QueryBuilder
    {
        return $this->issued($journey->workspace_id)->whereNotNull('contact_id');
    }

    private function issued(int $workspaceId): QueryBuilder
    {
        return DB::table('sales_documents')
            ->where('workspace_id', $workspaceId)
            ->where('type', DocumentType::Invoice->value)
            ->where('status', SalesDocumentStatus::Issued->value)
            ->whereNotNull('issued_at');
    }

    /** An enrolment's columns once it leaves for $reason. */
    private function left(string $reason): array
    {
        return ['status' => MarketingJourneyEnrolment::EXITED, 'exit_reason' => $reason, 'finished_at' => now(), 'next_run_at' => null, 'updated_at' => now()];
    }
}
