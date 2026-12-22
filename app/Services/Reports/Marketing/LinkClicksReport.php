<?php

namespace App\Services\Reports\Marketing;

use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;

/**
 * Link Clicks (Doc 21 section 21.35 - Phase J1): the links of campaign
 * e-mails clicked in a period, by campaign or journey - how many times, in
 * how many e-mails, and each one's share of the clicks. Most clicked first.
 */
class LinkClicksReport extends MarketingReport
{
    public function build(Workspace $workspace, array $filters): ReportTable
    {
        [$from, $to] = $this->instants($workspace, $filters);
        $clicks      = $this->marketing->links($workspace, $from, $to, $filters);
        $campaigns   = $this->marketing->campaigns($clicks->pluck('campaign_id')->unique()->values()->all());
        $rows        = [];

        foreach ($clicks as $click) {
            [$source, $name, $link] = $this->sourceOf($campaigns->get($click->campaign_id), $filters);

            // A link in several of a journey's e-mails is one row: each e-mail is of one campaign alone.
            $key = "{$source} {$click->url}";
            $rows[$key] ??= ['url' => $click->url, 'campaign' => $name, 'clicks' => 0, 'emails' => 0, 'link' => $link];
            $rows[$key]['clicks'] += (int) $click->clicks;
            $rows[$key]['emails'] += (int) $click->emails;
        }

        $total   = (int) array_sum(array_column($rows, 'clicks'));
        $clicked = $this->marketing->clicked($workspace, $from, $to, $filters);

        usort($rows, fn (array $a, array $b) => $b['clicks'] <=> $a['clicks'] ?: $b['emails'] <=> $a['emails'] ?: strcmp($a['url'], $b['url']) ?: strcmp($a['campaign'], $b['campaign']));

        return new ReportTable(
            title: $filters['report_name'] ?? 'Link Clicks',
            period: $this->scope($filters),
            columns: [
                $this->column('campaign', 'Campaign'),
                $this->column('url', 'Link'),
                $this->column('clicks', 'Clicks', 'number'),
                $this->column('emails', 'E-mails', 'number'),
                $this->column('share', 'Share of Clicks', 'percent'),
            ],
            rows: array_map(fn (array $row) => [...$row, 'share' => $this->share($row['clicks'], $total)], $rows),
            totals: ['campaign' => 'Total', 'clicks' => $total, 'emails' => $clicked, 'share' => $total > 0 ? '100.0' : null],
            summary: [
                ['label' => 'Clicks', 'value' => (string) $total, 'currency' => null, 'type' => 'number'],
                ['label' => 'E-mails Clicked', 'value' => (string) $clicked, 'currency' => null, 'type' => 'number'],
            ],
            notes: [
                'The clicks made in the period, whenever the e-mail went. E-mails are how many a link was clicked in, each once; one with several links clicked counts for each of them, and once in the total.',
                'Clicks are counted while Settings → Marketing track them. Some mail services open links by themselves to check them, which counts as a click.',
            ],
        );
    }
}
