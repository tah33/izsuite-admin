<?php

namespace App\Repositories\User;

use App\Models\User\MarketingCampaign;
use App\Models\User\MarketingCampaignMessage;
use App\Models\User\MarketingEngagement;
use App\Models\User\MarketingSetting;
use App\Models\User\MarketingSuppression;
use Illuminate\Support\Collection;

/**
 * Doc 21 Phase D1: what recipients did with campaign e-mails (21.16) - the
 * e-mail a tracking token names, each open, click and unsubscribe recorded,
 * and a campaign's figures and links.
 */
class MarketingEngagementRepository
{
    /** The campaign e-mail whose tracking token is $token: only its hash is kept. */
    public function messageByToken(string $token): ?MarketingCampaignMessage
    {
        return MarketingCampaignMessage::query()->where('token_hash', hash('sha256', $token))->first();
    }

    public function message(int $id): ?MarketingCampaignMessage
    {
        return MarketingCampaignMessage::query()->find($id);
    }

    public function record(MarketingCampaignMessage $message, string $type, ?string $url = null): void
    {
        MarketingEngagement::query()->create([
            'workspace_id' => $message->workspace_id,
            'campaign_id'  => $message->campaign_id,
            'message_id'   => $message->id,
            'contact_id'   => $message->contact_id,
            'type'         => $type,
            'url'          => $url !== null ? mb_substr($url, 0, 2048) : null,
            'occurred_at'  => now(),
        ]);
    }

    /**
     * What $message's business's Settings track now.
     *
     * @return array{opens: bool, clicks: bool}
     */
    public function tracking(MarketingCampaignMessage $message): array
    {
        $settings = MarketingSetting::query()->where('workspace_id', $message->workspace_id)->first(['track_opens', 'track_clicks']);

        return ['opens' => (bool) ($settings?->track_opens ?? true), 'clicks' => (bool) ($settings?->track_clicks ?? true)];
    }

    /** Whether $message's address stands on its business's suppression list. */
    public function suppressed(MarketingCampaignMessage $message): bool
    {
        return MarketingSuppression::query()
            ->where('workspace_id', $message->workspace_id)
            ->where('channel', 'email')
            ->where('address', MarketingSuppression::normalize('email', $message->address))
            ->whereNull('removed_at')
            ->exists();
    }

    /** Whether $message already has an engagement of $type. */
    public function has(MarketingCampaignMessage $message, string $type): bool
    {
        return MarketingEngagement::query()->where('message_id', $message->id)->where('type', $type)->exists();
    }

    /**
     * $campaign's figures: of each type, how many there were and how many of
     * its e-mails had one.
     *
     * @return array<string, array{total: int, unique: int}>
     */
    public function figures(MarketingCampaign $campaign): array
    {
        $rows = MarketingEngagement::query()
            ->where('campaign_id', $campaign->id)
            ->groupBy('type')
            ->selectRaw('type, COUNT(*) AS total, COUNT(DISTINCT message_id) AS messages')
            ->toBase()
            ->get()
            ->keyBy('type');

        return collect(MarketingEngagement::TYPES)->mapWithKeys(fn (string $type) => [$type => [
            'total'  => (int) ($rows[$type]->total ?? 0),
            'unique' => (int) ($rows[$type]->messages ?? 0),
        ]])->all();
    }

    /**
     * Doc 21 Phase E3c: how many of each of the campaigns $ids' e-mails were
     * opened, and clicked, by campaign - those with neither left out.
     *
     * @return array<int, array{open: int, click: int}>
     */
    public function uniqueCounts(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $counts = [];

        $rows = MarketingEngagement::query()
            ->whereIn('campaign_id', $ids)
            ->whereIn('type', [MarketingEngagement::OPEN, MarketingEngagement::CLICK])
            ->groupBy('campaign_id', 'type')
            ->selectRaw('campaign_id, type, COUNT(DISTINCT message_id) AS messages')
            ->toBase()
            ->get();

        foreach ($rows as $row) {
            $counts[(int) $row->campaign_id] ??= [MarketingEngagement::OPEN => 0, MarketingEngagement::CLICK => 0];
            $counts[(int) $row->campaign_id][$row->type] = (int) $row->messages;
        }

        return $counts;
    }

    /**
     * $campaign's links, by how many of its e-mails clicked them, most first.
     *
     * @return Collection<int, object{url: string, total: int, messages: int}>
     */
    public function links(MarketingCampaign $campaign, int $limit = 10): Collection
    {
        return MarketingEngagement::query()
            ->where('campaign_id', $campaign->id)
            ->where('type', MarketingEngagement::CLICK)
            ->groupBy('url')
            ->selectRaw('url, COUNT(*) AS total, COUNT(DISTINCT message_id) AS messages')
            ->orderByDesc('messages')
            ->orderByDesc('total')
            ->orderBy('url')
            ->limit($limit)
            ->toBase()
            ->get();
    }
}
