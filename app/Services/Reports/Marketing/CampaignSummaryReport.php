<?php

namespace App\Services\Reports\Marketing;

use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;

/**
 * Campaign Summary (Doc 21 section 21.35 - Phase J1): the campaigns and
 * journeys with an e-mail that went in a period - whom each went to and
 * when, how many e-mails, the share opened and the share clicked, how many
 * led to a purchase, and what those came to for whoever may see Sales'
 * values. The latest first.
 */
class CampaignSummaryReport extends MarketingReport
{
    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $base  = $workspace->base_currency;
        $sees  = $this->seesSales();
        $led   = $this->led($workspace, $filters);
        $rows  = [];

        foreach ($this->counted($workspace, $filters) as $key => $row) {
            if ($row['sent'] === 0) {
                continue;
            }

            $rows[] = [
                'group'       => $row['group'],
                'audience'    => $row['audience'],
                'sent_on'     => $this->dayOf($workspace, $row['first_at']),
                ...$this->figures($row, $led['rows'][$key] ?? null),
                'link'        => $row['link'],
                'first_at'    => $row['first_at'],
            ];
        }

        usort($rows, fn (array $a, array $b) => strcmp($b['first_at'], $a['first_at']) ?: strcmp($a['group'], $b['group']));

        return new ReportTable(
            title: $filters['report_name'] ?? 'Campaign Summary',
            period: $this->scope($filters),
            columns: [
                $this->column('group', 'Campaign'),
                $this->column('audience', 'Audience'),
                $this->column('sent_on', 'Sent On', 'date'),
                $this->column('sent', 'E-mails', 'number'),
                $this->column('open_rate', 'Open Rate', 'percent'),
                $this->column('click_rate', 'Click Rate', 'percent'),
                $this->column('conversions', 'Conversions', 'number'),
                ...($sees ? [$this->column('sales', 'Attributed Sales', 'money', $base)] : []),
            ],
            rows: array_map(fn (array $row) => array_diff_key($row, ['first_at' => true, 'opened' => true, 'clicked' => true, ...($sees ? [] : ['sales' => true])]), $rows),
            totals: $this->total($rows, $led['total'], $sees),
            summary: [
                ['label' => 'Campaigns and Journeys', 'value' => (string) count($rows), 'currency' => null, 'type' => 'number'],
                ['label' => 'E-mails', 'value' => (string) array_sum(array_column($rows, 'sent')), 'currency' => null, 'type' => 'number'],
                ...($sees ? [['label' => 'Attributed Sales', 'value' => $led['total']['sales'], 'currency' => $base]] : []),
            ],
            notes: [
                'The campaigns and journeys with an e-mail that went in the period, and what those e-mails have led to since. Sent On is the day the first of them went.',
                self::ESTIMATE,
                'Conversions are the e-mails that led to an order or a sale. '.$this->attributed($workspace),
            ],
        );
    }

    /** A row's figures, from its counts and what it $led to. */
    private function figures(array $row, ?array $led): array
    {
        return [
            'sent'        => $row['sent'],
            'opened'      => $row['open'],
            'clicked'     => $row['click'],
            'open_rate'   => $this->share($row['open'], $row['sent']),
            'click_rate'  => $this->share($row['click'], $row['sent']),
            'conversions' => $led['conversions'] ?? 0,
            'sales'       => $led['sales'] ?? '0.00',
        ];
    }

    private function total(array $rows, array $led, bool $sees): array
    {
        $counts = $this->counts($rows, ['sent', 'opened', 'clicked']);

        return [
            'group'       => 'Total',
            'sent'        => $counts['sent'],
            'open_rate'   => $this->share($counts['opened'], $counts['sent']),
            'click_rate'  => $this->share($counts['clicked'], $counts['sent']),
            'conversions' => $led['conversions'],
            ...($sees ? ['sales' => $led['sales']] : []),
        ];
    }
}
