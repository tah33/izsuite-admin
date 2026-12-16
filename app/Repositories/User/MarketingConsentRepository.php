<?php

namespace App\Repositories\User;

use App\Models\User\Contact;
use App\Models\User\CrmLead;
use App\Models\User\CrmOption;
use App\Models\User\MarketingConsent;
use App\Models\User\Workspace;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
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
     * 21.5 - Phase A1), by the answer standing for each purpose - its latest:
     * Subscribed with a consent given for one of them, not expired before
     * $today; Unsubscribed with answers standing there but none such - one
     * refused or withdrawn; the rest - none, or only consents expired - Not
     * Set. Reached: the contacts subscribed on any channel. A lead's answers
     * are CRM's; an archived or merged contact is not counted.
     *
     * @return array{contacts: int, reached: int, channels: array<string, array{subscribed: int, unsubscribed: int}>}
     */
    public function channelStatuses(Workspace $workspace, string $today): array
    {
        // Per channel and contact: subscribed on it, and whether an answer standing there declines.
        $perContact = DB::table('marketing_consents as r')
            ->join('contacts', 'contacts.id', '=', 'r.contact_id')
            ->where('r.workspace_id', $workspace->id)
            ->where('contacts.is_active', true)
            ->whereNotExists(fn (Builder $later) => $later->select(DB::raw(1))->from('marketing_consents as l')
                ->whereColumn('l.contact_id', 'r.contact_id')->whereColumn('l.purpose_id', 'r.purpose_id')->whereColumn('l.channel', 'r.channel')
                ->where(fn (Builder $after) => $after->whereColumn('l.recorded_at', '>', 'r.recorded_at')
                    ->orWhere(fn (Builder $same) => $same->whereColumn('l.recorded_at', 'r.recorded_at')->whereColumn('l.id', '>', 'r.id'))))
            ->groupBy('r.channel', 'r.contact_id')
            ->select('r.channel', 'r.contact_id')
            ->selectRaw('MAX(CASE WHEN r.status = ? AND (r.expires_on IS NULL OR r.expires_on >= ?) THEN 1 ELSE 0 END) AS subscribed', [MarketingConsent::GIVEN, $today])
            ->selectRaw('MAX(CASE WHEN r.status IN (?, ?) THEN 1 ELSE 0 END) AS declined', [MarketingConsent::REFUSED, MarketingConsent::WITHDRAWN]);

        $channels = DB::query()->fromSub($perContact, 'c')
            ->groupBy('c.channel')
            ->select('c.channel')
            ->selectRaw('SUM(c.subscribed) AS subscribed')
            ->selectRaw('SUM(CASE WHEN c.subscribed = 0 AND c.declined = 1 THEN 1 ELSE 0 END) AS unsubscribed')
            ->get()
            ->keyBy('channel');

        return [
            'contacts' => Contact::query()->where('workspace_id', $workspace->id)->where('is_active', true)->count(),
            'reached'  => DB::query()->fromSub($perContact, 'c')->where('c.subscribed', 1)->distinct()->count('c.contact_id'),
            'channels' => collect(MarketingConsent::CHANNELS)->mapWithKeys(fn (string $channel) => [$channel => [
                'subscribed'   => (int) ($channels[$channel]->subscribed ?? 0),
                'unsubscribed' => (int) ($channels[$channel]->unsubscribed ?? 0),
            ]])->all(),
        ];
    }
}
