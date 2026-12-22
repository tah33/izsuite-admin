<?php

namespace App\Services\Reports\Marketing;

use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;

/**
 * Communication Cost (Doc 21 sections 21.30 and 21.35 - Phase J2): the
 * campaign e-mails a period took - by month, or by campaign or journey - and
 * what they cost: each goes through izSuite's own mail service and is
 * included in the package, against its number a month. A provider's charges
 * have their columns for when one is connected; none is added silently.
 */
class CommunicationCostReport extends MarketingReport
{
    /** Each grouping's column heading. */
    public const GROUPS = ['month' => 'Month', 'campaign' => 'Campaign'];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by        = array_key_exists($filters['group_by'] ?? '', self::GROUPS) ? $filters['group_by'] : 'month';
        $base      = $workspace->base_currency;
        $counted   = array_filter($this->counted($workspace, $filters, $by), fn (array $row) => $row['sent'] > 0 || $by === 'month');
        $figures   = fn (int $emails) => ['emails' => $emails, 'included' => $emails, 'charged' => 0, 'charges' => '0.00'];
        $rows      = array_map(fn (array $row) => ['group' => $row['group'], ...$figures($row['sent']), 'link' => $row['link'] ?? null], $this->sorted($counted, $by, 'sent'));
        $emails    = array_sum(array_column($rows, 'emails'));
        $allowance = $this->controls->show($workspace)['allowance'];

        return new ReportTable(
            title: $filters['report_name'] ?? 'Communication Cost',
            period: $this->scope($filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                $this->column('emails', 'Campaign E-mails', 'number'),
                $this->column('included', 'Included in Your Plan', 'number'),
                $this->column('charged', 'Through a Provider', 'number'),
                $this->column('charges', 'Provider Charges', 'money', $base),
            ],
            rows: $rows,
            totals: ['group' => 'Total', ...$figures($emails)],
            summary: [
                ['label' => 'Campaign E-mails', 'value' => (string) $emails, 'currency' => null, 'type' => 'number'],
                ['label' => 'Provider Charges', 'value' => '0.00', 'currency' => $base],
                ['label' => 'Sent This Month', 'value' => (string) $allowance['used'], 'currency' => null, 'type' => 'number'],
                ['label' => 'Your Plan a Month', 'value' => $allowance['limit'] === null ? 'No Limit' : (string) $allowance['limit'], 'currency' => null, 'type' => $allowance['limit'] === null ? 'text' : 'number'],
            ],
            notes: [
                'Campaigns\' and journeys\' e-mails, on the day each went. They go through izSuite\'s own mail service, so none has a charge of its own: they count towards your plan\'s number a month. E-mails asking for feedback, about carts left behind and to confirm a consent do not.',
                'Were a provider connected, what it charges would show here. It would not become an expense by itself: record its invoice in Purchases or Expenses.',
            ],
            chart: $by === 'month' ? ['label' => 'group', 'value' => 'emails'] : null,
        );
    }
}
