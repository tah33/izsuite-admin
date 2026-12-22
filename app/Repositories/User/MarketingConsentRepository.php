<?php

namespace App\Repositories\User;

use App\Models\User\Contact;
use App\Models\User\CrmLead;
use App\Models\User\CrmOption;
use App\Models\User\MarketingConsent;
use App\Models\User\MarketingSuppression;
use App\Models\User\Workspace;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/** A business's marketing consent answers (Doc 17 Phase I3), a contact's or a lead's - and how each channel stands (Doc 21 Phase A1). */
class MarketingConsentRepository
{
    /** What a row shows: its purpose, and who recorded and withdrew it. */
    private const SHOWN_WITH = ['purpose:id,name', 'recorder:id,first_name,last_name', 'withdrawer:id,first_name,last_name'];

    /**
     * The answers of $workspace's record whose $column (contact_id or
     * lead_id) is $id, the latest first.
     */
    public function forRecord(Workspace $workspace, string $column, int $id): Collection
    {
        return MarketingConsent::query()
            ->where('workspace_id', $workspace->id)
            ->where($column, $id)
            ->with(self::SHOWN_WITH)
            ->orderByDesc('recorded_at')
            ->orderByDesc('id')
            ->get();
    }

    /** One of the answers of the record whose $column is $id. */
    public function findForRecord(Workspace $workspace, string $column, int $id, int $consentId): ?MarketingConsent
    {
        return MarketingConsent::query()->where('workspace_id', $workspace->id)->where($column, $id)->find($consentId);
    }

    /**
     * The answer standing for $purposeId on $channel of the record whose
     * $column is $id - the latest - locked until it is saved.
     */
    public function standing(Workspace $workspace, string $column, int $id, int $purposeId, string $channel): ?MarketingConsent
    {
        return MarketingConsent::query()
            ->where('workspace_id', $workspace->id)
            ->where($column, $id)
            ->where('purpose_id', $purposeId)
            ->where('channel', $channel)
            ->orderByDesc('recorded_at')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();
    }

    /** Made through the business, so its workspace is never read from $data. */
    public function create(Workspace $workspace, array $data): MarketingConsent
    {
        return $workspace->marketingConsents()->create($data)->load(self::SHOWN_WITH);
    }

    public function update(MarketingConsent $consent, array $data): MarketingConsent
    {
        $consent->update($data);

        return $consent->load(self::SHOWN_WITH);
    }

    /**
     * Doc 21 Phase A2b: the consents given standing on $channel - each the
     * latest for its contact and purpose - of $workspace's contacts whose
     * e-mail is $email, as the suppression list keeps it, and of contact
     * $contactId; merged ones aside, their answers having gone with them.
     * From Phase A2c, those waiting to be confirmed too. Locked until saved:
     * those an unsubscribe withdraws.
     */
    public function agreedByEmail(Workspace $workspace, string $email, ?int $contactId, string $channel): Collection
    {
        $contacts = DB::table('contacts')
            ->where('workspace_id', $workspace->id)
            ->whereNull('merged_into_id')
            ->where(fn (Builder $query) => $query->whereRaw('LOWER(TRIM(email)) = ?', [$email])->when($contactId, fn (Builder $query, int $id) => $query->orWhere('id', $id)))
            ->pluck('id');

        return MarketingConsent::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('contact_id', $contacts)
            ->where('channel', $channel)
            ->with(['purpose:id,name', 'contact:id,name'])
            ->orderByDesc('recorded_at')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->get()
            ->unique(fn (MarketingConsent $consent) => "{$consent->contact_id}:{$consent->purpose_id}")
            ->whereIn('status', [MarketingConsent::GIVEN, MarketingConsent::PENDING])
            ->values();
    }

    /** Doc 21 Phase A2c: the consent whose link to confirm it has $token, with its contact, purpose and business; none for a token never made. */
    public function findByConfirmToken(string $token): ?MarketingConsent
    {
        return MarketingConsent::query()->with(['contact', 'purpose:id,name', 'workspace'])->where('confirm_token_hash', hash('sha256', $token))->first();
    }

    /** Doc 21 Phase A2c: consent $id, with its contact, purpose and business - for the e-mail asking to confirm it. */
    public function findToConfirm(int $id): ?MarketingConsent
    {
        return MarketingConsent::query()->with(['contact', 'purpose:id,name', 'workspace'])->find($id);
    }

    /** Doc 21 Phase A2c: $consent read again, its row locked until the transaction ends, with what it had loaded. */
    public function locked(MarketingConsent $consent): MarketingConsent
    {
        return MarketingConsent::query()->whereKey($consent->id)->lockForUpdate()->firstOrFail()->setRelations($consent->getRelations());
    }

    /** $lead's answers are its contact's now as well (Phase C1's conversion): each names both. */
    public function carryToContact(CrmLead $lead, int $contactId): void
    {
        MarketingConsent::query()->where('lead_id', $lead->id)->update(['contact_id' => $contactId]);
    }

    /** Whether any answer is about $purpose: it is then switched off, not deleted. */
    public function usesPurpose(CrmOption $purpose): bool
    {
        return MarketingConsent::query()->where('purpose_id', $purpose->id)->exists();
    }

    /** Whether $contact gave any answer: it is then deactivated, not deleted, as its history stays. */
    public function usesContact(Contact $contact): bool
    {
        return MarketingConsent::query()->where('contact_id', $contact->id)->exists();
    }

    /**
     * How $workspace's active contacts stand on each channel (Doc 21 section
     * 21.5 - Phases A1 and A2a): the suppression list first - Invalid, then
     * Suppressed, then Unsubscribed - then the answer standing for each
     * purpose - its latest: Subscribed with a consent given for one of them,
     * not expired before $today; Unsubscribed with answers standing there but
     * none such - one refused or withdrawn; the rest - none, or only consents
     * expired - Not Set. Reached: the contacts subscribed on any channel, and
     * not blocked there. A lead's answers are CRM's; an archived or merged
     * contact is not counted. As MarketingContactStatus says it for one.
     * With $among (Phase B2a), only the contacts it selects - a subquery of
     * their ids, an audience's: a closure for a static one's list, a query for
     * a dynamic one's rules (Phase B2b) - are counted.
     *
     * @return array{contacts: int, reached: int, channels: array<string, array{subscribed: int, unsubscribed: int, suppressed: int, invalid: int}>}
     */
    public function channelStatuses(Workspace $workspace, string $today, Closure|Builder|null $among = null): array
    {
        $perContact = $this->perContact($workspace, $today, $among);

        $channels = DB::query()->fromSub($perContact, 'c')
            ->groupBy('c.channel')
            ->select('c.channel')
            ->selectRaw('SUM(CASE WHEN c.blocked = 0 AND c.subscribed = 1 THEN 1 ELSE 0 END) AS subscribed')
            // Phase A2c: a consent given over one pending, and one pending over one refused or withdrawn.
            ->selectRaw('SUM(CASE WHEN c.blocked = 0 AND c.subscribed = 0 AND c.pending = 1 THEN 1 ELSE 0 END) AS pending')
            ->selectRaw('SUM(CASE WHEN c.blocked = 1 OR (c.blocked = 0 AND c.subscribed = 0 AND c.pending = 0 AND c.declined = 1) THEN 1 ELSE 0 END) AS unsubscribed')
            ->selectRaw('SUM(CASE WHEN c.blocked = 2 THEN 1 ELSE 0 END) AS suppressed')
            ->selectRaw('SUM(CASE WHEN c.blocked = 3 THEN 1 ELSE 0 END) AS invalid')
            ->get()
            ->keyBy('channel');

        return [
            'contacts' => Contact::query()->where('workspace_id', $workspace->id)->where('is_active', true)->when($among !== null, fn ($query) => $query->whereIn('id', $among))->count(),
            'reached'  => DB::query()->fromSub($perContact, 'c')->where('c.blocked', 0)->where('c.subscribed', 1)->distinct()->count('c.contact_id'),
            'channels' => collect(MarketingConsent::CHANNELS)->mapWithKeys(fn (string $channel) => [$channel => [
                'subscribed'   => (int) ($channels[$channel]->subscribed ?? 0),
                'pending'      => (int) ($channels[$channel]->pending ?? 0),
                'unsubscribed' => (int) ($channels[$channel]->unsubscribed ?? 0),
                'suppressed'   => (int) ($channels[$channel]->suppressed ?? 0),
                'invalid'      => (int) ($channels[$channel]->invalid ?? 0),
            ]])->all(),
        ];
    }

    /**
     * Doc 21 Phase B2a: on each channel, how many of the active contacts
     * $among selects may be sent marketing there - 21.8's eligible count:
     * subscribed and not blocked, with the address the channel needs - an
     * e-mail; for SMS, messaging apps and calls their phone, else their
     * alternative one; push none - each address once, as each gets one
     * message a campaign.
     *
     * @return array<string, int>
     */
    public function eligible(Workspace $workspace, string $today, Closure|Builder $among): array
    {
        $phone   = $this->number("COALESCE(NULLIF(TRIM(k.phone), ''), NULLIF(TRIM(k.alt_phone), ''))");
        $counted = DB::query()->fromSub($this->perContact($workspace, $today, $among), 'c')
            ->join('contacts as k', 'k.id', '=', 'c.contact_id')
            ->where('c.blocked', 0)
            ->where('c.subscribed', 1)
            ->groupBy('c.channel')
            ->select('c.channel')
            ->selectRaw("COUNT(DISTINCT NULLIF(LOWER(TRIM(k.email)), '')) AS emails")
            ->selectRaw("COUNT(DISTINCT NULLIF({$phone}, '')) AS phones")
            ->selectRaw('COUNT(DISTINCT k.id) AS contacts')
            ->get()
            ->keyBy('channel');

        return collect(MarketingConsent::CHANNELS)->mapWithKeys(fn (string $channel) => [$channel => (int) match (true) {
            $channel === 'email'                                           => $counted[$channel]->emails ?? 0,
            in_array($channel, MarketingSuppression::PHONE_CHANNELS, true) => $counted[$channel]->phones ?? 0,
            default                                                        => $counted[$channel]->contacts ?? 0,
        }])->all();
    }

    /**
     * Doc 21 Phase B2b: the ids of $workspace's active contacts whose status
     * on $channel - as channelStatuses() counts it - is one of $statuses
     * (subscribed, pending, unsubscribed, suppressed, invalid), as a subquery
     * for whereIn(). Not Set is every other contact's: a dynamic audience's
     * consent rule takes those out.
     */
    public function withStatus(Workspace $workspace, string $today, string $channel, array $statuses): Builder
    {
        $status = "CASE WHEN c.blocked = 3 THEN 'invalid' WHEN c.blocked = 2 THEN 'suppressed' WHEN c.blocked = 1 THEN 'unsubscribed'"
            ." WHEN c.subscribed = 1 THEN 'subscribed' WHEN c.pending = 1 THEN 'pending' WHEN c.declined = 1 THEN 'unsubscribed' ELSE 'not_set' END";

        return DB::query()->fromSub($this->perContact($workspace, $today, null), 'c')
            ->where('c.channel', $channel)
            ->whereIn(DB::raw($status), $statuses)
            ->select('c.contact_id');
    }

    /** Doc 21 Phase J2: the ids of the contacts channelStatuses() counts as reached, as a subquery. */
    public function reachedIds(Workspace $workspace, string $today): Builder
    {
        return DB::query()->fromSub($this->perContact($workspace, $today, null), 'c')->where('c.blocked', 0)->where('c.subscribed', 1)->select('c.contact_id')->distinct();
    }

    /**
     * Doc 21 Phase J2: since when each entry standing on the suppression list
     * has reached an active contact - contact_id and moment - in the queries
     * suppressed() has, to union.
     *
     * @return list<Builder>
     */
    public function blockedSince(Workspace $workspace): array
    {
        return array_map(fn (Builder $entries) => $entries->select('k.id as contact_id')->selectRaw('s.created_at AS moment'), $this->suppressed($workspace, null));
    }

    /**
     * Per channel and active contact - only those $among selects, with it -
     * what stands: subscribed on it, whether an answer declines, whether one
     * waits to be confirmed, and the strongest entry on the suppression list
     * reaching them (blocked: 3 Invalid, 2 Suppressed, 1 Unsubscribed, else 0).
     */
    private function perContact(Workspace $workspace, string $today, Closure|Builder|null $among): Builder
    {
        // Per channel and contact, from the answers standing: subscribed on it, and whether one declines.
        $answers = DB::table('marketing_consents as r')
            ->join('contacts', 'contacts.id', '=', 'r.contact_id')
            ->where('r.workspace_id', $workspace->id)
            ->where('contacts.is_active', true)
            ->when($among !== null, fn (Builder $query) => $query->whereIn('contacts.id', $among))
            ->whereNotExists(fn (Builder $later) => $later->select(DB::raw(1))->from('marketing_consents as l')
                ->whereColumn('l.contact_id', 'r.contact_id')->whereColumn('l.purpose_id', 'r.purpose_id')->whereColumn('l.channel', 'r.channel')
                ->where(fn (Builder $after) => $after->whereColumn('l.recorded_at', '>', 'r.recorded_at')
                    ->orWhere(fn (Builder $same) => $same->whereColumn('l.recorded_at', 'r.recorded_at')->whereColumn('l.id', '>', 'r.id'))))
            ->groupBy('r.channel', 'r.contact_id')
            ->select('r.channel', 'r.contact_id')
            ->selectRaw('MAX(CASE WHEN r.status = ? AND (r.expires_on IS NULL OR r.expires_on >= ?) THEN 1 ELSE 0 END) AS subscribed', [MarketingConsent::GIVEN, $today])
            ->selectRaw('MAX(CASE WHEN r.status IN (?, ?) THEN 1 ELSE 0 END) AS declined', [MarketingConsent::REFUSED, MarketingConsent::WITHDRAWN])
            // Phase A2c: agreed to online, waiting to be confirmed.
            ->selectRaw('MAX(CASE WHEN r.status = ? THEN 1 ELSE 0 END) AS pending', [MarketingConsent::PENDING])
            ->selectRaw('0 AS blocked');

        // With the suppression list's (Phase A2a): per channel and contact, the strongest entry reaching them - 3 Invalid, 2 Suppressed, 1 Unsubscribed.
        foreach ($this->suppressed($workspace, $among) as $entries) {
            $answers->unionAll($entries);
        }

        return DB::query()->fromSub($answers, 'u')
            ->groupBy('u.channel', 'u.contact_id')
            ->select('u.channel', 'u.contact_id')
            ->selectRaw('MAX(u.subscribed) AS subscribed')
            ->selectRaw('MAX(u.declined) AS declined')
            ->selectRaw('MAX(u.pending) AS pending')
            ->selectRaw('MAX(u.blocked) AS blocked');
    }

    /**
     * Per channel and active contact - only those $among selects, with it -
     * the entries standing on $workspace's suppression list that reach them -
     * for them, or for their e-mail, phone or alternative phone, compared as
     * the list keeps addresses - each with its weight: 3 Invalid, 2
     * Suppressed, 1 Unsubscribed. Four queries, one for each way an entry
     * reaches a contact, to union.
     *
     * @return list<Builder>
     */
    private function suppressed(Workspace $workspace, Closure|Builder|null $among): array
    {
        $weight = "CASE WHEN s.reason IN ('invalid', 'bounced') THEN 3 WHEN s.reason = 'unsubscribed' THEN 1 ELSE 2 END";
        $part   = fn (\Closure $reaches) => DB::table('marketing_suppressions as s')
            ->join('contacts as k', $reaches)
            ->where('s.workspace_id', $workspace->id)
            ->whereNull('s.removed_at')
            ->where('k.is_active', true)
            ->when($among !== null, fn (Builder $query) => $query->whereIn('k.id', $among))
            ->select('s.channel', 'k.id as contact_id')
            ->selectRaw('0 AS subscribed')
            ->selectRaw('0 AS declined')
            ->selectRaw('0 AS pending')
            ->selectRaw("{$weight} AS blocked");

        return [
            $part(fn (JoinClause $join) => $join->on('k.id', '=', 's.contact_id')),
            $part(fn (JoinClause $join) => $join->on('k.workspace_id', '=', 's.workspace_id')->where('s.channel', 'email')->on('s.address', '=', DB::raw('LOWER(TRIM(k.email))'))),
            $part(fn (JoinClause $join) => $join->on('k.workspace_id', '=', 's.workspace_id')->whereIn('s.channel', MarketingSuppression::PHONE_CHANNELS)->on('s.address', '=', DB::raw($this->number('k.phone')))),
            $part(fn (JoinClause $join) => $join->on('k.workspace_id', '=', 's.workspace_id')->whereIn('s.channel', MarketingSuppression::PHONE_CHANNELS)->on('s.address', '=', DB::raw($this->number('k.alt_phone')))),
        ];
    }

    /** A phone number in SQL as the suppression list keeps one: without spaces, dashes, brackets or dots. */
    private function number(string $column): string
    {
        return "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM({$column}), ' ', ''), '-', ''), '(', ''), ')', ''), '.', '')";
    }
}
