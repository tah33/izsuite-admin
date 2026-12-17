<?php

namespace App\Repositories\User;

use App\Models\User\Contact;
use App\Models\User\MarketingCampaign;
use App\Models\User\MarketingCampaignMessage;
use App\Models\User\MarketingConsent;
use App\Models\User\MarketingTemplate;
use App\Models\User\Workspace;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Doc 21 Phase C3a: whom a campaign reaches, and its messages (21.13,
 * 21.15). A recipient is one of the audience's active contacts whose latest
 * answer for the campaign's consent purpose by e-mail is Given and not
 * expired, whom the suppression list does not reach by e-mail, with an
 * e-mail address - each address once, its first contact's. Since Phase
 * C4a, none in a country the business sends no campaigns to (21.18).
 */
class MarketingCampaignMessageRepository
{
    public const PER_PAGE = 25;

    /**
     * Who $among selects - an audience's contacts, see
     * AudienceRepository::memberIds() - as the campaign reaches them: how
     * many are active contacts; agreed to $purposeId by e-mail; of those, on
     * the suppression list; without an e-mail address; in one of $countries,
     * which campaigns are not sent to; and the recipients.
     *
     * @return array{members: int, agreed: int, blocked: int, no_address: int, excluded: int, recipients: int}
     */
    public function reach(Workspace $workspace, Closure|Builder $among, int $purposeId, string $today, array $countries = []): array
    {
        $agreed = fn () => $this->agreed($workspace, $among, $purposeId, $today);

        return [
            'members'    => $this->members($workspace, $among)->count(),
            'agreed'     => $agreed()->count(),
            'blocked'    => $agreed()->whereExists($this->suppressed($workspace))->count(),
            'no_address' => $agreed()->whereNotExists($this->suppressed($workspace))->whereRaw("TRIM(COALESCE(k.email, '')) = ''")->count(),
            // Phase C4a: of those with an address, in a country campaigns are not sent to.
            'excluded'   => $countries === [] ? 0 : $agreed()->whereNotExists($this->suppressed($workspace))->whereRaw("TRIM(COALESCE(k.email, '')) <> ''")->whereIn('k.billing_country', $countries)->count(),
            'recipients' => DB::query()->fromSub($this->recipients($workspace, $among, $purposeId, $today, $countries), 'r')->count(),
        ];
    }

    /**
     * The recipients' contacts, in order, each with the address it is sent
     * to ($contact->recipient_address) - for the checks to look over, and
     * for sending to take.
     */
    public function recipientContacts(Workspace $workspace, Closure|Builder $among, int $purposeId, string $today, ?int $limit = null, array $countries = []): EloquentBuilder
    {
        return Contact::query()
            ->joinSub($this->recipients($workspace, $among, $purposeId, $today, $countries), 'r', 'r.contact_id', '=', 'contacts.id')
            ->select('contacts.*', 'r.address as recipient_address')
            ->orderBy('contacts.id')
            ->when($limit !== null, fn ($query) => $query->limit($limit));
    }

    /** $rows - each a message's columns - kept, Queued or Skipped, in one insert a chunk. */
    public function createMany(array $rows): void
    {
        $now = now();

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('marketing_campaign_messages')->insert(array_map(fn (array $row) => [...$row, 'created_at' => $now, 'updated_at' => $now], $chunk));
        }
    }

    /**
     * Phase C4a: how many of the recipients' addresses had $cap campaign
     * e-mails or more since $since - those the frequency cap holds back.
     */
    public function capped(Workspace $workspace, Closure|Builder $among, int $purposeId, string $today, array $countries, int $cap, CarbonInterface $since): int
    {
        return DB::query()
            ->fromSub($this->recipients($workspace, $among, $purposeId, $today, $countries), 'r')
            ->where(fn (Builder $sent) => $sent->selectRaw('COUNT(*)')->from('marketing_campaign_messages as m')
                ->where('m.workspace_id', $workspace->id)
                ->whereColumn('m.address', 'r.address')
                ->where('m.status', MarketingCampaignMessage::SENT)
                ->where('m.sent_at', '>=', $since), '>=', $cap)
            ->count();
    }

    /** The next $limit of $campaign's messages still Queued, in order, with their contact - since Phase C4a, none waiting for its next try. */
    public function queued(MarketingCampaign $campaign, int $limit): Collection
    {
        return MarketingCampaignMessage::query()
            ->where('campaign_id', $campaign->id)
            ->where('status', MarketingCampaignMessage::QUEUED)
            ->where(fn ($due) => $due->whereNull('retry_at')->orWhere('retry_at', '<=', now()))
            ->with('contact', 'version')
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    public function update(MarketingCampaignMessage $message, array $data): void
    {
        $message->update($data);
    }

    /** $campaign's messages not yet sent marked Cancelled: how many. */
    public function cancelQueued(MarketingCampaign $campaign): int
    {
        return MarketingCampaignMessage::query()
            ->where('campaign_id', $campaign->id)
            ->where('status', MarketingCampaignMessage::QUEUED)
            ->update(['status' => MarketingCampaignMessage::CANCELLED, 'updated_at' => now()]);
    }

    /** How many of $campaign's messages have each status - every status, none at 0. */
    public function counts(MarketingCampaign $campaign): array
    {
        $counts = MarketingCampaignMessage::query()
            ->where('campaign_id', $campaign->id)
            ->groupBy('status')
            ->selectRaw('status, COUNT(*) AS total')
            ->pluck('total', 'status');

        return collect(MarketingCampaignMessage::STATUSES)->mapWithKeys(fn (string $status) => [$status => (int) ($counts[$status] ?? 0)])->all();
    }

    /** A page of $campaign's messages, in order - with $filters' status, and an address or contact's name like $filters' search. */
    public function page(MarketingCampaign $campaign, array $filters, int $page): LengthAwarePaginator
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $like   = '%'.addcslashes($search, '%_\\').'%';

        return MarketingCampaignMessage::query()
            ->where('campaign_id', $campaign->id)
            ->when(filled($filters['status'] ?? null), fn ($query) => $query->where('status', $filters['status']))
            ->when($search !== '', fn ($query) => $query->where(fn ($match) => $match->where('address', 'like', $like)
                ->orWhereHas('contact', fn ($contact) => $contact->where('name', 'like', $like))))
            ->with('contact:id,name', 'version:id,version')
            ->orderBy('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);
    }

    /** Whether contact $contactId may still be sent marketing for $purposeId by e-mail: agreed, not expired, and off the suppression list. */
    public function stillAgreed(Workspace $workspace, int $contactId, int $purposeId, string $today): bool
    {
        return $this->agreed($workspace, [$contactId], $purposeId, $today)->whereNotExists($this->suppressed($workspace))->exists();
    }

    /**
     * Doc 21 Phase E3c: how many e-mails each of the campaigns $ids sent, by
     * campaign - those that sent none left out.
     *
     * @return array<int, int>
     */
    public function sentCounts(array $ids): array
    {
        return $ids === [] ? [] : MarketingCampaignMessage::query()
            ->whereIn('campaign_id', $ids)
            ->where('status', MarketingCampaignMessage::SENT)
            ->groupBy('campaign_id')
            ->selectRaw('campaign_id, COUNT(*) AS total')
            ->pluck('total', 'campaign_id')
            ->map(fn ($total) => (int) $total)
            ->all();
    }

    /** How many of $campaign's messages went. */
    public function sentCount(MarketingCampaign $campaign): int
    {
        return MarketingCampaignMessage::query()->where('campaign_id', $campaign->id)->where('status', MarketingCampaignMessage::SENT)->count();
    }

    /** Phase C4a: when the next of $campaign's messages waiting for another try is tried - null when none waits. */
    public function nextRetry(MarketingCampaign $campaign): ?CarbonImmutable
    {
        $at = MarketingCampaignMessage::query()->where('campaign_id', $campaign->id)->where('status', MarketingCampaignMessage::QUEUED)->min('retry_at');

        return $at === null ? null : CarbonImmutable::parse($at);
    }

    /** Phase C4a: how many campaign e-mails the business sent since $since - for its daily limit and its plan's month. */
    public function sentSince(Workspace $workspace, CarbonInterface $since): int
    {
        return MarketingCampaignMessage::query()->where('workspace_id', $workspace->id)->where('status', MarketingCampaignMessage::SENT)->where('sent_at', '>=', $since)->count();
    }

    /** Phase C4a: how many campaign e-mails $address had from the business since $since - for the frequency cap. */
    public function sentTo(Workspace $workspace, string $address, CarbonInterface $since): int
    {
        return MarketingCampaignMessage::query()->where('workspace_id', $workspace->id)->where('address', $address)->where('status', MarketingCampaignMessage::SENT)->where('sent_at', '>=', $since)->count();
    }

    /** Message $id locked until the transaction ends, with its campaign and contact (Doc 21 Phase D3a): its response followed up once. */
    public function lockedForFollowUp(int $id): ?MarketingCampaignMessage
    {
        return MarketingCampaignMessage::query()->lockForUpdate()->with(['campaign', 'contact'])->find($id);
    }

    /**
     * How many of $campaign's recipients' responses went to a lead, and how
     * many planned an activity (Phase D3a).
     *
     * @return array{leads: int, activities: int}
     */
    public function followUpCounts(MarketingCampaign $campaign): array
    {
        $row = MarketingCampaignMessage::query()->where('campaign_id', $campaign->id)
            ->selectRaw('COUNT(crm_lead_id) as leads, COUNT(crm_activity_id) as activities')
            ->first();

        return ['leads' => (int) $row?->leads, 'activities' => (int) $row?->activities];
    }

    /** Whether any of $campaign's messages is still Queued. */
    public function hasQueued(MarketingCampaign $campaign): bool
    {
        return MarketingCampaignMessage::query()->where('campaign_id', $campaign->id)->where('status', MarketingCampaignMessage::QUEUED)->exists();
    }

    /** The name of a campaign of the business that sent a message with $template - in $language only, if given - or null. */
    public function sentWith(Workspace $workspace, MarketingTemplate $template, ?string $language = null): ?string
    {
        return DB::table('marketing_campaign_messages as m')
            ->join('marketing_template_versions as v', 'v.id', '=', 'm.template_version_id')
            ->join('marketing_campaigns as c', 'c.id', '=', 'm.campaign_id')
            ->where('m.workspace_id', $workspace->id)
            ->where('v.template_id', $template->id)
            ->when($language !== null, fn ($query) => $query->where('v.language', $language))
            ->where('m.status', MarketingCampaignMessage::SENT)
            ->orderBy('c.id')
            ->value('c.name');
    }

    /** The audience's active contacts. */
    private function members(Workspace $workspace, Closure|Builder|array $among): Builder
    {
        return DB::table('contacts as k')
            ->where('k.workspace_id', $workspace->id)
            ->where('k.is_active', true)
            ->whereNull('k.merged_into_id')
            ->whereIn('k.id', $among);
    }

    /** Those of them whose latest answer for $purposeId by e-mail is Given, and not expired on $today. */
    private function agreed(Workspace $workspace, Closure|Builder|array $among, int $purposeId, string $today): Builder
    {
        return $this->members($workspace, $among)
            ->whereExists(fn (Builder $given) => $given->select(DB::raw(1))->from('marketing_consents as r')
                ->whereColumn('r.contact_id', 'k.id')
                ->where('r.workspace_id', $workspace->id)
                ->where('r.purpose_id', $purposeId)
                ->where('r.channel', MarketingCampaign::EMAIL)
                ->where('r.status', MarketingConsent::GIVEN)
                ->where(fn (Builder $current) => $current->whereNull('r.expires_on')->orWhere('r.expires_on', '>=', $today))
                ->whereNotExists(fn (Builder $later) => $later->select(DB::raw(1))->from('marketing_consents as l')
                    ->whereColumn('l.contact_id', 'r.contact_id')->whereColumn('l.purpose_id', 'r.purpose_id')->whereColumn('l.channel', 'r.channel')
                    ->where(fn (Builder $after) => $after->whereColumn('l.recorded_at', '>', 'r.recorded_at')
                        ->orWhere(fn (Builder $same) => $same->whereColumn('l.recorded_at', 'r.recorded_at')->whereColumn('l.id', '>', 'r.id')))));
    }

    /**
     * The recipients: those who agreed, not on the suppression list, with an
     * address, in none of $countries - each address once, its first contact's.
     */
    private function recipients(Workspace $workspace, Closure|Builder $among, int $purposeId, string $today, array $countries = []): Builder
    {
        return $this->agreed($workspace, $among, $purposeId, $today)
            ->whereRaw("TRIM(COALESCE(k.email, '')) <> ''")
            ->whereNotExists($this->suppressed($workspace))
            ->when($countries !== [], fn (Builder $query) => $query->where(fn (Builder $country) => $country->whereNull('k.billing_country')->orWhereNotIn('k.billing_country', $countries)))
            ->groupBy(DB::raw('LOWER(TRIM(k.email))'))
            ->selectRaw('MIN(k.id) AS contact_id')
            ->selectRaw('LOWER(TRIM(k.email)) AS address');
    }

    /** An entry standing on the suppression list that reaches contact k by e-mail: for them, or for their address. */
    private function suppressed(Workspace $workspace): Closure
    {
        return fn (Builder $entry) => $entry->select(DB::raw(1))->from('marketing_suppressions as s')
            ->where('s.workspace_id', $workspace->id)
            ->whereNull('s.removed_at')
            ->where('s.channel', MarketingCampaign::EMAIL)
            ->where(fn (Builder $reaches) => $reaches->whereColumn('s.contact_id', 'k.id')->orWhere('s.address', '=', DB::raw('LOWER(TRIM(k.email))')));
    }
}
