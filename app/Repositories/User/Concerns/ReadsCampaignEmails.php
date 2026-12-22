<?php

namespace App\Repositories\User\Concerns;

use App\Models\User\Workspace;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** The business's campaign e-mails, campaigns' and journeys', as Marketing's Overview (Doc 21 Phase I3a) and its reports (Phase J1) narrow them. */
trait ReadsCampaignEmails
{
    /**
     * $workspace's campaign e-mails (m) with their campaigns (c), as $filters
     * narrow them: by the campaign's own location - of location_ids (any, for
     * null), and with location_id chosen those for it and those for the whole
     * business - and by campaign_id, journey_id, audience_id, channel, and
     * group_id: the contacts in it now.
     */
    protected function campaignEmails(Workspace $workspace, array $filters): Builder
    {
        return DB::table('marketing_campaign_messages as m')
            ->join('marketing_campaigns as c', 'c.id', '=', 'm.campaign_id')
            ->where('m.workspace_id', $workspace->id)
            ->when($filters['location_ids'] !== null, fn (Builder $query) => $query->whereIn('c.location_id', $filters['location_ids']))
            ->when($filters['location_id'] ?? null, fn (Builder $query, $id) => $query->where(fn (Builder $query) => $query->where('c.location_id', (int) $id)->orWhereNull('c.location_id')))
            ->when($filters['campaign_id'] ?? null, fn (Builder $query, $id) => $query->where('c.id', (int) $id))
            ->when($filters['journey_id'] ?? null, fn (Builder $query, $id) => $query->where('c.journey_id', (int) $id))
            ->when($filters['audience_id'] ?? null, fn (Builder $query, $id) => $query->where('c.audience_id', (int) $id))
            ->when($filters['channel'] ?? null, fn (Builder $query, string $channel) => $query->where('c.channel', $channel))
            ->when($filters['group_id'] ?? null, fn (Builder $query, $id) => $query->whereIn('m.contact_id', DB::table('customer_group_contacts')->select('contact_id')->where('customer_group_id', (int) $id)));
    }
}
