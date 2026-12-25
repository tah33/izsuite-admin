<?php

namespace App\Services\Admin\Privacy;

/**
 * What a business's data export holds (Doc 15 section 15.24): each file, and
 * the table it is of. A table a new phase brings joins OWN or CHILDREN - or
 * LEFT_OUT, with why. BusinessExportTablesTest fails until it is in one.
 */
final class BusinessExportTables
{
    private const SETTINGS = 'Settings: they hold no records.';

    private const KEYS = 'Links, codes and devices that let someone in: whoever has one could use it.';

    private const WORKINGS = "The app's own workings: nothing the business entered or made.";

    private const OURS = "izSuite's own records of the business.";

    /** file => the business's own table: one with a workspace_id. */
    public const OWN = [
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
        // CRM's (Doc 17): its leads, its lists - lead sources, lost reasons, activity types - its pipelines, what was done and written, and the custom fields leads' and opportunities' custom_fields name by id.
        'leads'                => 'crm_leads',
        'crm-lists'            => 'crm_options',
        'crm-pipelines'        => 'crm_pipelines',
        'opportunities'        => 'crm_opportunities',
        'lead-duplicate-reviews' => 'crm_duplicate_reviews',
        'crm-activities'       => 'crm_activities',
        'crm-emails'           => 'crm_emails',
        'crm-custom-fields'    => 'crm_custom_fields',
        // Point of Sale's (Doc 18): its payment methods, which its payments name, its registers and sessions, and what was sold, held, returned and moved in cash.
        'pos-payment-methods'  => 'pos_payment_methods',
        'pos-registers'        => 'pos_registers',
        'pos-sessions'         => 'pos_sessions',
        'pos-orders'           => 'pos_orders',
        'pos-held-orders'      => 'pos_held_orders',
        'pos-returns'          => 'pos_returns',
        'pos-cash-movements'   => 'pos_cash_movements',
        // eCommerce's (Doc 19): its storefronts and what they sell, how they deliver and are paid, their customers, and their orders.
        'storefronts'                 => 'storefronts',
        'storefront-pages'            => 'storefront_pages',
        'storefront-domains'          => 'storefront_domains',
        'storefront-customers'        => 'storefront_customers',
        'catalog-products'            => 'catalog_products',
        'catalog-product-variants'    => 'catalog_product_variants',
        'catalog-categories'          => 'catalog_categories',
        'catalog-collections'         => 'catalog_collections',
        'shipping-zones'              => 'shipping_zones',
        'shipping-methods'            => 'shipping_methods',
        'pickup-points'               => 'pickup_points',
        'ecommerce-payment-methods'   => 'ecommerce_payment_methods',
        'ecommerce-discounts'         => 'ecommerce_discounts',
        'ecommerce-carts'             => 'ecommerce_carts',
        'ecommerce-orders'            => 'ecommerce_orders',
        'ecommerce-payment-failures'  => 'ecommerce_payment_failures',
        'ecommerce-fulfilments'       => 'ecommerce_fulfilments',
        'ecommerce-order-deliveries'  => 'ecommerce_order_deliveries',
        'ecommerce-order-downloads'   => 'ecommerce_order_downloads',
        'ecommerce-returns'           => 'ecommerce_returns',
        'ecommerce-refunds'           => 'ecommerce_refunds',
        'ecommerce-quote-requests'    => 'ecommerce_quote_requests',
        'ecommerce-reviews'           => 'ecommerce_reviews',
        // Customer Subscriptions' (Doc 20): its plans, who is on each, what was billed, changed, paused and used, and the payments customers reported.
        'customer-plans'                  => 'customer_plans',
        'customer-usage-metrics'          => 'customer_usage_metrics',
        'customer-subscriptions'          => 'customer_subscriptions',
        'customer-subscription-periods'   => 'customer_subscription_periods',
        'customer-subscription-changes'   => 'customer_subscription_changes',
        'customer-subscription-pauses'    => 'customer_subscription_pauses',
        'customer-subscription-events'    => 'customer_subscription_events',
        'customer-usage-records'          => 'customer_usage_records',
        'customer-payment-reports'        => 'customer_subscription_payment_reports',
        // Marketing's (Doc 21): consent and the suppression list, groups and audiences, templates, campaigns with their messages and what came of them, journeys and who went into each, and feedback.
        'marketing-consents'            => 'marketing_consents',
        'marketing-suppressions'        => 'marketing_suppressions',
        'customer-groups'               => 'customer_groups',
        'audiences'                     => 'audiences',
        'audience-fields'               => 'audience_fields',
        'marketing-templates'           => 'marketing_templates',
        'marketing-campaigns'           => 'marketing_campaigns',
        'marketing-campaign-messages'   => 'marketing_campaign_messages',
        'marketing-engagements'         => 'marketing_engagements',
        'marketing-journeys'            => 'marketing_journeys',
        'marketing-journey-enrolments'  => 'marketing_journey_enrolments',
        'feedback-templates'            => 'feedback_templates',
        'feedback-links'                => 'feedback_links',
        'feedback-requests'             => 'feedback_requests',
        'feedback-answers'              => 'feedback_answers',
        // Loyalty's (Doc 21): programmes with their tiers and rewards, members and each entry of their points, coupons and gift cards with their use, and referrals.
        'loyalty-programmes'            => 'loyalty_programmes',
        'loyalty-tiers'                 => 'loyalty_tiers',
        'loyalty-members'               => 'loyalty_memberships',
        'loyalty-point-entries'         => 'loyalty_point_entries',
        'loyalty-tier-changes'          => 'loyalty_tier_changes',
        'loyalty-rewards'               => 'loyalty_rewards',
        'loyalty-reward-redemptions'    => 'loyalty_reward_redemptions',
        'loyalty-coupons'               => 'loyalty_coupons',
        'loyalty-coupon-redemptions'    => 'loyalty_coupon_redemptions',
        'loyalty-gift-cards'            => 'loyalty_gift_cards',
        'loyalty-gift-card-entries'     => 'loyalty_gift_card_entries',
        'loyalty-referral-programmes'   => 'loyalty_referral_programmes',
        'loyalty-referral-codes'        => 'loyalty_referral_codes',
        'loyalty-referrals'             => 'loyalty_referrals',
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
    public const CHILDREN = [
        'member-locations'     => ['workspace_member_locations', 'workspace_member_id', 'workspace_members', ['workspace_member_id', 'location_id']],
        'payment-account-locations' => ['payment_account_locations', 'payment_account_id', 'payment_accounts', ['payment_account_id', 'location_id']],
        'item-components'      => ['item_components', 'combo_id', 'items'],
        'sales-document-lines' => ['sales_document_lines', 'sales_document_id', 'sales_documents'],
        'sales-document-revisions' => ['sales_document_revisions', 'sales_document_id', 'sales_documents'],
        'sales-delivery-lines' => ['sales_delivery_lines', 'sales_delivery_id', 'sales_deliveries'],
        'sales-return-lines'   => ['sales_return_lines', 'sales_return_id', 'sales_returns'],
        'price-list-rules'     => ['price_list_rules', 'price_list_id', 'price_lists'],
        'price-list-customers' => ['price_list_contacts', 'price_list_id', 'price_lists', ['price_list_id', 'contact_id']],
        'price-list-groups'    => ['price_list_groups', 'price_list_id', 'price_lists', ['price_list_id', 'customer_group_id']],
        'price-list-locations' => ['price_list_locations', 'price_list_id', 'price_lists', ['price_list_id', 'location_id']],
        'sales-team-members'   => ['sales_team_members', 'sales_team_id', 'sales_teams', ['sales_team_id', 'user_id']],
        // CRM's: what a lead or an opportunity is for, and each stage an opportunity was at.
        'crm-pipeline-stages'  => ['crm_stages', 'crm_pipeline_id', 'crm_pipelines'],
        'lead-items'           => ['crm_lead_items', 'crm_lead_id', 'crm_leads'],
        'opportunity-items'    => ['crm_opportunity_items', 'crm_opportunity_id', 'crm_opportunities'],
        'opportunity-stages'   => ['crm_stage_visits', 'crm_opportunity_id', 'crm_opportunities'],
        // Point of Sale's: what each register takes and who sells at it, each session's Z reports, and the lines of what was sold and returned.
        'pos-register-payment-methods' => ['pos_register_payment_methods', 'pos_register_id', 'pos_registers', ['pos_register_id', 'pos_payment_method_id']],
        'pos-register-cashiers'        => ['pos_register_cashiers', 'pos_register_id', 'pos_registers', ['pos_register_id', 'user_id']],
        'pos-session-closings'         => ['pos_session_closings', 'pos_session_id', 'pos_sessions'],
        'pos-order-lines'              => ['pos_order_lines', 'pos_order_id', 'pos_orders'],
        'pos-order-payments'           => ['pos_order_payments', 'pos_order_id', 'pos_orders'],
        'pos-return-lines'             => ['pos_return_lines', 'pos_return_id', 'pos_returns'],
        // eCommerce's: where each product is sold and the customer groups it is for, what a discount is for, and the lines of its carts, orders and the rest.
        'catalog-product-storefronts'   => ['catalog_product_storefronts', 'catalog_product_id', 'catalog_products', ['catalog_product_id', 'storefront_id']],
        'catalog-product-groups'        => ['catalog_product_groups', 'catalog_product_id', 'catalog_products', ['catalog_product_id', 'customer_group_id']],
        'catalog-collection-products'   => ['catalog_collection_products', 'catalog_collection_id', 'catalog_collections', ['catalog_collection_id', 'catalog_product_id']],
        'catalog-collection-groups'     => ['catalog_collection_groups', 'catalog_collection_id', 'catalog_collections', ['catalog_collection_id', 'customer_group_id']],
        'storefront-customer-addresses' => ['storefront_customer_addresses', 'storefront_customer_id', 'storefront_customers'],
        'ecommerce-discount-products'   => ['ecommerce_discount_products', 'ecommerce_discount_id', 'ecommerce_discounts', ['ecommerce_discount_id', 'catalog_product_id']],
        'ecommerce-discount-categories' => ['ecommerce_discount_categories', 'ecommerce_discount_id', 'ecommerce_discounts', ['ecommerce_discount_id', 'item_category_id']],
        'ecommerce-discount-customers'  => ['ecommerce_discount_contacts', 'ecommerce_discount_id', 'ecommerce_discounts', ['ecommerce_discount_id', 'contact_id']],
        'ecommerce-cart-lines'          => ['ecommerce_cart_lines', 'ecommerce_cart_id', 'ecommerce_carts'],
        'ecommerce-order-lines'         => ['ecommerce_order_lines', 'ecommerce_order_id', 'ecommerce_orders'],
        'ecommerce-order-promotions'    => ['ecommerce_order_promotions', 'ecommerce_order_id', 'ecommerce_orders'],
        'ecommerce-order-emails'        => ['ecommerce_order_emails', 'ecommerce_order_id', 'ecommerce_orders'],
        'ecommerce-fulfilment-lines'    => ['ecommerce_fulfilment_lines', 'ecommerce_fulfilment_id', 'ecommerce_fulfilments'],
        'ecommerce-return-lines'        => ['ecommerce_return_lines', 'ecommerce_return_id', 'ecommerce_returns'],
        'ecommerce-quote-request-items' => ['ecommerce_quote_request_items', 'ecommerce_quote_request_id', 'ecommerce_quote_requests'],
        'ecommerce-review-reports'      => ['ecommerce_review_reports', 'ecommerce_review_id', 'ecommerce_reviews'],
        // Customer Subscriptions': what a plan and a subscription are made of, and each version of a plan.
        'customer-plan-lines'           => ['customer_plan_lines', 'customer_plan_id', 'customer_plans'],
        'customer-plan-versions'        => ['customer_plan_versions', 'customer_plan_id', 'customer_plans'],
        'customer-subscription-lines'   => ['customer_subscription_lines', 'customer_subscription_id', 'customer_subscriptions'],
        // Marketing's: who is in each customer group and static audience, contacts' values in the Audience fields, a template's languages and versions, and a journey's steps.
        'customer-group-contacts'     => ['customer_group_contacts', 'customer_group_id', 'customer_groups', ['customer_group_id', 'contact_id']],
        'audience-contacts'           => ['audience_contacts', 'audience_id', 'audiences', ['audience_id', 'contact_id']],
        'contact-audience-values'     => ['contact_audience_values', 'audience_field_id', 'audience_fields'],
        'marketing-template-versions' => ['marketing_template_versions', 'template_id', 'marketing_templates'],
        'marketing-journey-steps'     => ['marketing_journey_steps', 'journey_id', 'marketing_journeys'],
        // Loyalty's: how a programme gives points, for whom and where, the points still held with their last day, and what a coupon is for.
        'loyalty-earning-rules'         => ['loyalty_earning_rules', 'programme_id', 'loyalty_programmes'],
        'loyalty-programme-exclusions'  => ['loyalty_programme_exclusions', 'programme_id', 'loyalty_programmes'],
        'loyalty-programme-groups'      => ['loyalty_programme_groups', 'programme_id', 'loyalty_programmes', ['programme_id', 'customer_group_id']],
        'loyalty-programme-locations'   => ['loyalty_programme_locations', 'programme_id', 'loyalty_programmes', ['programme_id', 'location_id']],
        'loyalty-point-lots'            => ['loyalty_point_lots', 'membership_id', 'loyalty_memberships'],
        'loyalty-coupon-items'          => ['loyalty_coupon_items', 'coupon_id', 'loyalty_coupons'],
        'loyalty-coupon-groups'         => ['loyalty_coupon_groups', 'coupon_id', 'loyalty_coupons', ['coupon_id', 'customer_group_id']],
        'purchase-lines'       => ['purchase_lines', 'purchase_id', 'purchases'],
        'expense-lines'        => ['expense_lines', 'expense_id', 'expenses'],
    ];

    /** Columns that let someone in, or spend, though their name does not say so: table => columns. */
    public const SECRETS = [
        'loyalty_gift_cards'         => ['code'],
        'ecommerce_order_deliveries' => ['license_keys'],
    ];

    /** The business's tables that are in no file, each with why. */
    public const LEFT_OUT = [
        'crm_settings'                   => self::SETTINGS,
        'crm_assignment_rules'           => self::SETTINGS,
        'crm_scoring_rules'              => self::SETTINGS,
        'crm_email_templates'            => self::SETTINGS,
        'customer_subscription_settings' => self::SETTINGS,
        'document_numbering'             => self::SETTINGS,
        'document_templates'             => self::SETTINGS,
        'ecommerce_settings'             => self::SETTINGS,
        'email_settings'                 => self::SETTINGS,
        'expense_settings'               => self::SETTINGS,
        'marketing_settings'             => self::SETTINGS,
        'pos_settings'                   => self::SETTINGS,
        'purchase_settings'              => self::SETTINGS,
        'sales_settings'                 => self::SETTINGS,
        'customer_portal_links'          => self::KEYS,
        'document_links'                 => self::KEYS,
        'ecommerce_payment_links'        => self::KEYS,
        'marketing_unsubscribe_links'    => self::KEYS,
        'pos_devices'                    => self::KEYS,
        'storefront_customer_codes'      => self::KEYS,
        'storefront_customer_tokens'     => self::KEYS,
        'idempotency_keys'               => self::WORKINGS,
        'imports'                        => self::WORKINGS,
        'import_rows'                    => self::WORKINGS,
        'notification_deliveries'        => self::WORKINGS,
        'user_notifications'             => self::WORKINGS,
        'workspace_sequences'            => self::WORKINGS,
        'legal_holds'                    => self::OURS,
        'privacy_requests'               => self::OURS,
        'subscription_credits'           => self::OURS,
        'subscription_refunds'           => self::OURS,
        'support_sessions'               => self::OURS,
        'tickets'                        => self::OURS,
        'ticket_messages'                => self::OURS,
        'workspace_app_logs'             => self::OURS,
        'workspace_apps'                 => self::OURS,
        'workspace_cards'                => self::OURS,
        'workspace_status_changes'       => self::OURS,
        'workspace_subscriptions'        => self::OURS,
        'workspace_usage_snapshots'      => self::OURS,
        // Who works for it is in members.csv, read with their names.
        'workspace_members'              => 'In members.csv, with their names.',
        'user_staff'                     => 'In members.csv, with their names.',
    ];
}
