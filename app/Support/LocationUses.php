<?php

namespace App\Support;

/**
 * What keeps a location from being deleted (Doc 12 section 19): the tables
 * that name one in a location_id, in the order they are looked in, each with
 * what the refusal says. Every table with a location is in one of the three
 * lists here - LocationDeletionTest reads the database to be sure of it - so a
 * new kind of record cannot be forgotten.
 */
final class LocationUses
{
    /** Records made at it: it is deactivated instead. */
    private const RECORDS = [
        'sales_documents'        => 'Sales documents were made at this location',
        'sales_payments'         => 'Payments were recorded at this location',
        'sales_deliveries'       => 'Deliveries were made from this location',
        'sales_returns'          => 'Returns were taken at this location',
        'customer_advances'      => 'Customer advances were taken at this location',
        'purchases'              => 'Purchases were made at this location',
        'supplier_payments'      => 'Supplier payments were recorded at this location',
        'expenses'               => 'Expenses were recorded at this location',
        'expense_payments'       => 'Expense payments were recorded at this location',
        'account_transfers'      => 'Transfers were made at this location',
        'account_transactions'   => 'Money moved at this location',
        // At no location, these would be seen only by those who may use every one.
        'crm_leads'              => 'Leads are at this location',
        'crm_opportunities'      => 'Opportunities are at this location',
        'crm_activities'         => 'CRM activities are at this location',
        'pos_registers'          => 'POS registers belong to this location',
        'pos_orders'             => 'POS sales were made at this location',
        'pos_held_orders'        => 'POS sales were put on hold at this location',
        'pos_returns'            => 'POS returns were taken at this location',
        'pos_cash_movements'     => 'Cash was moved at a register of this location',
        'storefronts'            => 'Storefronts sell from this location',
        'ecommerce_orders'       => 'Online orders were placed at this location',
        'ecommerce_fulfilments'  => 'Online orders were sent out from this location',
        // A draft's too, before any invoice.
        'customer_subscriptions' => 'Subscriptions are billed from this location',
        // Without it, these would be the whole business's.
        'marketing_campaigns'    => 'Campaigns belong to this location',
        'marketing_journeys'     => 'Journeys belong to this location',
        'feedback_requests'      => 'Feedback was asked for at this location',
        'feedback_answers'       => 'Feedback was given at this location',
    ];

    /** Settings that name it, which would quietly become the whole business's - or nobody's: they are changed first. */
    private const SETTINGS = [
        'payment_account_locations'   => 'Payment accounts belong to this location. Move them to another location, or to the whole business, first.',
        'price_list_locations'        => 'Price lists are limited to this location. Take it off them first.',
        'loyalty_programme_locations' => 'Loyalty programmes are limited to this location. Take it off them first.',
        'crm_assignment_rules'        => 'Lead assignment rules name this location. Change or delete them first.',
        'crm_scoring_rules'           => 'Lead scoring rules name this location. Change or delete them first.',
        'feedback_links'              => 'Feedback links are for this location. Change or delete them first.',
    ];

    /** Part of the location itself, or of who may use it: they go with it. */
    public const GO_WITH_IT = ['workspace_member_locations', 'workspace_members', 'pickup_points'];

    /** @return list<string> the tables looked in, in order */
    public static function tables(): array
    {
        return [...array_keys(self::RECORDS), ...array_keys(self::SETTINGS)];
    }

    /** Why a location that $table names is not deleted. */
    public static function refusal(string $table): string
    {
        return self::SETTINGS[$table] ?? self::RECORDS[$table].', so it cannot be deleted. Deactivate it instead.';
    }
}
