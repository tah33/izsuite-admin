<?php

namespace App\Services\Admin\Privacy;

use App\Models\User\Workspace;
use App\Repositories\Admin\BusinessExportRepository;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * A business's data as a ZIP of CSV files (Doc 15 section 15.24 - Phase
 * G1), one file for each kind of record, with a README saying what each is.
 * The first row of each names its columns. Secrets - passwords, tokens, keys
 * - are left out, and so are the stored files themselves, which files.csv
 * lists. Kept on the private disk until the request's export expires.
 */
class BusinessDataExport
{
    /** Where the exports are kept, on the private disk. */
    public const DIRECTORY = 'privacy-exports';

    /**
     * file => the business's own table. An app's settings are left out, as
     * they hold no records: Settings > Sales's, Purchases', Expenses', CRM's.
     */
    private const OWN = [
        'business-profile'     => 'business_settings',
        'locations'            => 'locations',
        'roles'                => 'workspace_roles',
        'contacts'             => 'contacts',
        'item-categories'      => 'item_categories',
        'item-brands'          => 'item_brands',
        'items'                => 'items',
        'sales-documents'      => 'sales_documents',
        'sales-payments'       => 'sales_payments',
        // The full Sales app's (Doc 16): deliveries, returns, advances and the credit applied to invoices, customers' answers through a document's link, price lists and sales teams.
        'sales-deliveries'     => 'sales_deliveries',
        'sales-returns'        => 'sales_returns',
        'customer-advances'    => 'customer_advances',
        'sales-allocations'    => 'sales_allocations',
        'customer-responses'   => 'customer_responses',
        'price-lists'          => 'price_lists',
        'sales-teams'          => 'sales_teams',
        // CRM's (Doc 17): its leads, its lists - lead sources, lost reasons, activity types - and its pipelines.
        'leads'                => 'crm_leads',
        'crm-lists'            => 'crm_options',
        'crm-pipelines'        => 'crm_pipelines',
        'opportunities'        => 'crm_opportunities',
        'lead-duplicate-reviews' => 'crm_duplicate_reviews',
        // Phase I3: contacts' and leads' marketing consent.
        'marketing-consents'   => 'marketing_consents',
        // Doc 21 Phase A2a: the suppression list.
        'marketing-suppressions' => 'marketing_suppressions',
        // Doc 21 Phase B1: customer groups.
        'customer-groups'      => 'customer_groups',
        // Doc 21 Phase B2a: audiences.
        'audiences'            => 'audiences',
        // Doc 21 Phase B3b: the Audience fields.
        'audience-fields'      => 'audience_fields',
        // Doc 21 Phase C1a: e-mail templates.
        'marketing-templates'  => 'marketing_templates',
        // Doc 21 Phase C2a: campaigns.
        'marketing-campaigns'  => 'marketing_campaigns',
        // Phase C3a: their messages - to whom each went, and how it fared.
        'marketing-campaign-messages' => 'marketing_campaign_messages',
        'marketing-engagements'       => 'marketing_engagements',
        // Doc 21 Phase E1: journeys, and who went into each.
        'marketing-journeys'            => 'marketing_journeys',
        'marketing-journey-enrolments'  => 'marketing_journey_enrolments',
        // Doc 21 Phase I1a: feedback - what is asked, who was asked, and what they answered.
        'feedback-templates'            => 'feedback_templates',
        'feedback-links'                => 'feedback_links',
        'feedback-requests'             => 'feedback_requests',
        'feedback-answers'              => 'feedback_answers',
        // Phase I4: the custom fields leads' and opportunities' custom_fields name by id.
        'crm-custom-fields'    => 'crm_custom_fields',
        // Point of Sale's (Doc 18): its payment methods, which its payments name.
        'pos-payment-methods'  => 'pos_payment_methods',
        'pos-registers'        => 'pos_registers',
        'pos-sessions'         => 'pos_sessions',
        'purchases'            => 'purchases',
        'supplier-payments'    => 'supplier_payments',
        'expense-categories'   => 'expense_categories',
        'expenses'             => 'expenses',
        'expense-payments'     => 'expense_payments',
        'payment-accounts'     => 'payment_accounts',
        'account-transactions' => 'account_transactions',
        'account-transfers'    => 'account_transfers',
        'tax-rates'            => 'tax_rates',
        'withholding-taxes'    => 'withholding_taxes',
        'payment-terms'        => 'payment_terms',
        'exchange-rates'       => 'exchange_rates',
        'comments'             => 'record_comments',
        'files'                => 'workspace_files',
        'document-emails'      => 'document_emails',
        'billing-details'      => 'workspace_billing',
        'izsuite-invoices'     => 'subscription_invoices',
        'izsuite-payments'     => 'subscription_payments',
        'activity-log'         => 'activity_logs',
    ];

    /**
     * file => [table, its column naming the parent, the parent table, and -
     * for a table without an id, one that only links two records - the
     * columns its rows are read in order of].
     */
    private const CHILDREN = [
        'item-components'      => ['item_components', 'combo_id', 'items'],
        'sales-document-lines' => ['sales_document_lines', 'sales_document_id', 'sales_documents'],
        'sales-delivery-lines' => ['sales_delivery_lines', 'sales_delivery_id', 'sales_deliveries'],
        'sales-return-lines'   => ['sales_return_lines', 'sales_return_id', 'sales_returns'],
        'price-list-rules'     => ['price_list_rules', 'price_list_id', 'price_lists'],
        'price-list-customers' => ['price_list_contacts', 'price_list_id', 'price_lists', ['price_list_id', 'contact_id']],
        'price-list-locations' => ['price_list_locations', 'price_list_id', 'price_lists', ['price_list_id', 'location_id']],
        // Doc 21 Phase B1: the contacts in each customer group.
        'customer-group-contacts' => ['customer_group_contacts', 'customer_group_id', 'customer_groups', ['customer_group_id', 'contact_id']],
        // Doc 21 Phase B2a: the contacts in each static audience.
        'audience-contacts'    => ['audience_contacts', 'audience_id', 'audiences', ['audience_id', 'contact_id']],
        // Doc 21 Phase B3b: each contact's values in the Audience fields.
        'contact-audience-values' => ['contact_audience_values', 'audience_field_id', 'audience_fields'],
        // Doc 21 Phase C1a: each language's versions of an e-mail template.
        'marketing-template-versions' => ['marketing_template_versions', 'template_id', 'marketing_templates'],
        'marketing-journey-steps'     => ['marketing_journey_steps', 'journey_id', 'marketing_journeys'],
        'sales-team-members'   => ['sales_team_members', 'sales_team_id', 'sales_teams', ['sales_team_id', 'user_id']],
        // Doc 18 Phase A2: what each register takes, and who sells at it.
        'pos-register-payment-methods' => ['pos_register_payment_methods', 'pos_register_id', 'pos_registers', ['pos_register_id', 'pos_payment_method_id']],
        'pos-register-cashiers'        => ['pos_register_cashiers', 'pos_register_id', 'pos_registers', ['pos_register_id', 'user_id']],
        // Phase B1: each session's Z reports.
        'pos-session-closings'         => ['pos_session_closings', 'pos_session_id', 'pos_sessions'],
        'crm-pipeline-stages'  => ['crm_stages', 'crm_pipeline_id', 'crm_pipelines'],
        // Doc 17 Phase D1: what an opportunity is for, and each stage it was at.
        'opportunity-items'    => ['crm_opportunity_items', 'crm_opportunity_id', 'crm_opportunities'],
        'opportunity-stages'   => ['crm_stage_visits', 'crm_opportunity_id', 'crm_opportunities'],
        'purchase-lines'       => ['purchase_lines', 'purchase_id', 'purchases'],
        'expense-lines'        => ['expense_lines', 'expense_id', 'expenses'],
    ];

    /** Columns never exported, by a part of their name. */
    private const SECRET = '/password|secret|token|credential|remember/i';

    public function __construct(
        private BusinessExportRepository $rows,
    ) {}

    /**
     * Builds $workspace's export, named after $name, on the private disk.
     *
     * @return array{path: string, size: int, files: int}
     */
    public function build(Workspace $workspace, string $name): array
    {
        $disk = Storage::disk('local');
        $path = self::DIRECTORY.'/'.$name.'-'.Str::random(24).'.zip';
        $disk->makeDirectory(self::DIRECTORY);

        $zip   = new ZipArchive;
        $temps = [];

        if ($zip->open($disk->path($path), ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("The export's file could not be made at {$path}.");
        }

        try {
            foreach ($this->sources($workspace) as $file => [$columns, $rows]) {
                $temps[] = $temp = $this->csv($columns, $rows);
                $zip->addFile($temp, "{$file}.csv");
            }

            $zip->addFromString('README.txt', $this->readme($workspace));
            $zip->close();
        } finally {
            array_map('unlink', array_filter($temps, 'is_file'));
        }

        return ['path' => $path, 'size' => $disk->size($path), 'files' => count($temps)];
    }

    /** @return iterable<string, array{0: list<string>, 1: LazyCollection}> file => [columns, rows] */
    private function sources(Workspace $workspace): iterable
    {
        yield 'members' => [['id', 'first_name', 'last_name', 'email', 'phone', 'role', 'status', 'created_at'], $this->rows->members($workspace->id)];

        foreach (self::OWN as $file => $table) {
            yield $file => [$this->columns($table), $this->rows->ownRows($table, $workspace->id)];
        }

        foreach (self::CHILDREN as $file => $child) {
            [$table, $foreignKey, $parent] = $child;

            yield $file => [$this->columns($table), $this->rows->childRows($table, $foreignKey, $parent, $workspace->id, $child[3] ?? ['id'])];
        }
    }

    /** @return list<string> $table's columns, without its secrets */
    private function columns(string $table): array
    {
        return array_values(array_filter($this->rows->columns($table), fn (string $column) => ! preg_match(self::SECRET, $column)));
    }

    /** $rows as a CSV file, $columns first: its temporary path. */
    private function csv(array $columns, LazyCollection $rows): string
    {
        $temp   = tempnam(sys_get_temp_dir(), 'izs-export-');
        $handle = fopen($temp, 'w');

        fputcsv($handle, $columns, escape: '');

        foreach ($rows as $row) {
            $row = (array) $row;
            fputcsv($handle, array_map(fn (string $column) => $row[$column] ?? null, $columns), escape: '');
        }

        fclose($handle);

        return $temp;
    }

    private function readme(Workspace $workspace): string
    {
        return implode("\n", [
            "izSuite data export of {$workspace->name} ({$workspace->businessId()})",
            'Made on '.now()->format('j F Y \a\t H:i').' UTC.',
            '',
            'Each CSV file holds one kind of record; its first row names the columns.',
            'Dates and times are in UTC. Amounts are as kept, without currency symbols.',
            'Files kept with the business - its logo, attachments - are listed in files.csv but not included.',
            'Passwords, keys and links are never exported.',
            '',
        ]);
    }
}
