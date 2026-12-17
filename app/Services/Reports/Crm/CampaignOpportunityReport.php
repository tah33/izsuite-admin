<?php

namespace App\Services\Reports\Crm;

use App\Models\User\CrmLead;
use App\Models\User\CrmOpportunity;
use App\Models\User\Workspace;
use App\Repositories\User\CrmLeadRepository;
use App\Repositories\User\CrmOpportunityRepository;
use App\Repositories\User\CrmPipelineRepository;
use App\Repositories\User\CrmSettingRepository;
use App\Repositories\User\ExpenseReportRepository;
use App\Repositories\User\PurchaseReportRepository;
use App\Repositories\User\SalesReportRepository;
use App\Services\Crm\LeadVisibility;
use App\Services\Crm\OpportunityForecast;
use App\Services\Crm\OpportunityVisibility;
use App\Services\Reports\ReportPeriod;
use App\Services\Reports\ReportTable;
use App\Services\Reports\SalesFigures;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\WorkspaceAccess;
use Carbon\CarbonImmutable;

/**
 * Campaign-to-Opportunity Results (Doc 17 section 17.29 - Doc 21 Phase D3a):
 * for each Marketing campaign a lead or an opportunity names - one converted
 * from a lead keeps the lead's - over the range: the leads added and how many
 * of them converted (while the business uses leads, for whoever may view
 * them), the opportunities added, those won and lost with the win rate and
 * the value won, and the open pipeline now. Only the records naming a
 * campaign count, and only those the user sees; values are in the base
 * currency at today's rates. What a campaign's e-mails sold - by link or in
 * the attribution period - is on its own page (Phase D2): opportunities are
 * estimates, not sales.
 */
class CampaignOpportunityReport extends OpportunityReport
{
    public function __construct(
        SalesReportRepository $sales,
        SalesFigures $figures,
        ReportPeriod $period,
        PurchaseReportRepository $purchases,
        ExpenseReportRepository $expenses,
        CrmOpportunityRepository $opportunities,
        CrmPipelineRepository $pipelines,
        OpportunityVisibility $visibility,
        OpportunityForecast $forecast,
        BusinessCalendar $calendar,
        protected CrmLeadRepository $leads,
        protected LeadVisibility $leadVisibility,
        protected CrmSettingRepository $settings,
        protected WorkspaceAccess $access,
    ) {
        parent::__construct($sales, $figures, $period, $purchases, $expenses, $opportunities, $pipelines, $visibility, $forecast, $calendar);
    }

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $user  = $filters['user'];
        $base  = $workspace->base_currency;
        $zone  = $this->calendar->timezone($workspace);
        $from  = CarbonImmutable::parse($filters['from'], $zone)->startOfDay()->utc();
        $to    = CarbonImmutable::parse($filters['to'], $zone)->endOfDay()->utc();
        $where = [...$this->narrowing($filters), 'campaigned' => true];

        $withLeads = $this->settings->forWorkspace($workspace)->usesLeads() && $this->access->allows($user, $workspace, 'crm.leads.view');

        $scope  = $this->visibility->scopeFor($workspace, $user);
        $added  = $this->opportunities->addedForReports($workspace, $scope, $where, $from, $to);
        $closed = $this->opportunities->forReports($workspace, $scope, $where, $filters['from'], $filters['to']);
        $open   = $this->opportunities->forReports($workspace, $scope, $where);
        $leads  = $withLeads ? $this->leads->forReports($workspace, $this->leadVisibility->scopeFor($workspace, $user), $where, $from, $to) : collect();
        $values = $this->forecast->baseValues($workspace, $closed->concat($open));

        $groups = [];

        foreach (['leads' => $leads, 'added' => $added, 'closed' => $closed, 'open' => $open] as $part => $records) {
            foreach ($records as $record) {
                $key = (string) $record->marketing_campaign_id;

                $groups[$key] ??= ['label' => (string) $record->campaign?->name, 'leads' => collect(), 'added' => collect(), 'closed' => collect(), 'open' => collect()];
                $groups[$key][$part]->push($record);
            }
        }

        $figures = function (array $group) use ($values, $withLeads) {
            $won = $group['closed']->where('status', CrmOpportunity::WON);

            return [
                ...($withLeads ? ['leads' => $group['leads']->count(), 'converted' => $group['leads']->where('status', CrmLead::CONVERTED)->count()] : []),
                'opportunities' => $group['added']->count(),
                'won'           => $won->count(),
                'lost'          => $group['closed']->count() - $won->count(),
                'rate'          => $this->share($won->count(), $group['closed']->count()),
                'won_value'     => $this->sum($won, $values)['total'],
                'pipeline'      => $this->sum($group['open'], $values)['total'],
            ];
        };

        $rows = array_map(fn (array $group) => ['group' => $group['label'], ...$figures($group)], array_values($groups));
        usort($rows, fn (array $a, array $b) => bccomp($b['won_value'], $a['won_value'], 2) ?: bccomp($b['pipeline'], $a['pipeline'], 2) ?: strcmp($a['group'], $b['group']));

        return new ReportTable(
            title: $filters['report_name'] ?? 'Campaign-to-Opportunity Results',
            period: $this->between($filters),
            columns: [
                $this->column('group', 'Campaign'),
                ...($withLeads ? [$this->column('leads', 'Leads Added', 'number'), $this->column('converted', 'Converted', 'number')] : []),
                $this->column('opportunities', 'Opportunities Added', 'number'),
                $this->column('won', 'Won', 'number'),
                $this->column('lost', 'Lost', 'number'),
                $this->column('rate', 'Win Rate', 'percent'),
                $this->column('won_value', 'Won Value', 'money', $base),
                $this->column('pipeline', 'Open Pipeline', 'money', $base),
            ],
            rows: $rows,
            totals: ['group' => 'Total', ...$figures(['leads' => $leads, 'added' => $added, 'closed' => $closed, 'open' => $open])],
            notes: array_values(array_filter([
                'From '.$this->day($filters['from'], $filters).' to '.$this->day($filters['to'], $filters).', by the Marketing campaign each names: '
                    .($withLeads ? 'the leads added and how many of them converted, ' : '')
                    .'the opportunities added, and those won and lost, with the win rate and the value won. An opportunity converted from a lead keeps its campaign. Open Pipeline is the open opportunities\' expected value now.',
                "Only the records naming a campaign, of those you see - archived opportunities left out. Values are in {$base} at today's rates. What a campaign's e-mails sold is on its page in Marketing.",
                $this->unratedNote($this->sum($closed->concat($open), $values)['unrated']),
                self::NOT_SALES,
            ])),
        );
    }
}
