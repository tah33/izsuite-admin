<?php

namespace App\Support;

/**
 * What a role can allow in a business (Doc 12 sections 12 to 14): permission
 * groups - the Core Workspace's, and each app's - each with its actions. A
 * permission is "group.action": "contacts.export", "sales.invoices.issue".
 * An app's groups count while the app is on (section 15); Lite and full
 * editions share them, so a full app takes over its Lite permissions.
 *
 * An action can need others (section 13: "Issue Invoice requires View and
 * Edit Draft"). expand() adds them, so a saved role always holds what its
 * permissions need: every action needs its group's View, Issue and Record
 * need Edit Draft, a draft needs the contacts and items it is made from, and
 * a payment the record it pays and the payment accounts.
 *
 * An app's values - amounts, prices, totals - have a View of their own
 * (section 14): a role without it sees the app's records with their values
 * hidden. Anything more than viewing such a record - making, changing,
 * sending, paying, exporting - needs its values in sight. So do items'
 * purchase prices, payment accounts' balances and full details, and tax
 * information: a role sees them only with their own permission, and needs it
 * to change what holds them. The Activity Log, which records them all as they
 * were, needs every one of them.
 *
 * ALL stands for every permission there is, apps turned on later included:
 * what the Business Owner and a role with full access hold.
 */
final class Permissions
{
    public const ALL = '*';

    private const VIEW = 'View';

    private const DRAFTS = ['view' => self::VIEW, 'create' => 'Create Draft', 'edit' => 'Edit Draft'];

    private const PAYMENTS = ['view' => self::VIEW, 'record' => 'Record Payment', 'reverse' => 'Reverse Payment'];

    private const ATTACHMENTS = ['view' => self::VIEW, 'manage' => 'Add or Remove'];

    private const APP_SETTINGS = ['manage' => 'Manage Application Settings'];

    /** group => [label, app family (null: Core Workspace), [action => label]], in the order a role shows them. */
    public const GROUPS = [
        'dashboard'        => ['Dashboard', null, ['view' => self::VIEW]],
        'contacts'         => ['Contacts', null, ['view' => self::VIEW, 'create' => 'Create', 'edit' => 'Edit', 'delete' => 'Delete', 'import' => 'Import', 'export' => 'Export', 'merge' => 'Merge']],
        'items'            => ['Items', null, ['view' => self::VIEW, 'create' => 'Create', 'edit' => 'Edit', 'delete' => 'Delete', 'import' => 'Import', 'export' => 'Export', 'costs' => 'View Purchase Prices or Costs']],
        'payment_accounts' => ['Payment Accounts', null, [
            'view' => self::VIEW, 'create' => 'Create', 'edit' => 'Edit', 'activate' => 'Archive and Restore', 'delete' => 'Delete', 'transfer' => 'Transfer Money', 'export' => 'Export',
            'balances' => 'View Balances', 'details' => 'View Full Account Details',
        ]],
        'documents'        => ['Documents', null, ['view' => self::VIEW, 'export' => 'Export', 'number' => 'Enter Numbers by Hand']],
        'reports'          => ['Reports', null, ['view' => 'View Reports', 'export' => 'Export']],
        'taxes'            => ['Tax Information', null, ['view' => 'View Tax Information']],
        // Another rate or tax than a sale, a purchase or an expense starts with (Doc 11 sections 7 and 11; TransactionOverrides).
        'transactions'     => ['Exchange Rates and Taxes', null, ['rate' => 'Change Exchange Rates', 'tax' => 'Change Taxes on Lines']],
        'settings'         => ['Settings', null, [
            'view'         => self::VIEW,
            'business'     => 'Manage Business Settings',
            'locations'    => 'Manage Locations',
            'currency_tax' => 'Manage Currency and Tax Settings',
            'numbering'    => 'Manage Document Numbering',
            'users'        => 'Manage Users and Roles',
            'apps'         => 'Manage Apps',
            'subscription' => 'Manage Subscription',
            'audit'        => 'View Activity Log',
        ]],

        'sales.quotations'   => ['Quotations', 'sales', [...self::DRAFTS, 'send' => 'Send or Share', 'cancel' => 'Cancel', 'delete' => 'Delete Draft']],
        'sales.proformas'    => ['Proforma Invoices', 'sales', [...self::DRAFTS, 'send' => 'Send or Share', 'cancel' => 'Cancel', 'delete' => 'Delete Draft']],
        // The full Sales app's (Doc 16 Phase B): a fourth element names the edition it shows with.
        'sales.orders'       => ['Sales Orders', 'sales', [
            ...self::DRAFTS, 'confirm' => 'Confirm, Hold or Complete', 'amend' => 'Edit Confirmed Orders', 'send' => 'Send or Share', 'cancel' => 'Cancel', 'delete' => 'Delete Draft',
            'invoice_beyond' => 'Invoice Beyond the Order',
        ], 'full'],
        // Delivery notes (Doc 16 Phase C): no values on them.
        'sales.deliveries'   => ['Deliveries', 'sales', [
            ...self::DRAFTS, 'deliver' => 'Mark Ready or Delivered', 'cancel' => 'Cancel', 'delete' => 'Delete Draft',
        ], 'full'],
        // Customer returns (Doc 16 Phase E): no values on them.
        'sales.returns'      => ['Returns', 'sales', [
            ...self::DRAFTS, 'authorise' => 'Authorise or Reject', 'receive' => 'Mark Received or Completed', 'cancel' => 'Cancel', 'delete' => 'Delete Draft',
        ], 'full'],
        'sales.invoices'     => ['Invoices', 'sales', [...self::DRAFTS, 'issue' => 'Issue', 'send' => 'Send or Share', 'void' => 'Void', 'delete' => 'Delete Draft']],
        'sales.payments'     => ['Customer Payments', 'sales', self::PAYMENTS],
        // Customer advances, and credit applied to invoices (Doc 16 Phase D1).
        'sales.advances'     => ['Customer Advances', 'sales', [
            'view' => self::VIEW, 'record' => 'Record Advance', 'apply' => 'Apply Advances and Credit', 'reverse' => 'Reverse Advance',
        ], 'full'],
        'sales.credit_notes' => ['Credit Notes', 'sales', [...self::DRAFTS, 'issue' => 'Issue', 'send' => 'Send or Share', 'void' => 'Void', 'delete' => 'Delete Draft']],
        'sales.refunds'      => ['Refunds', 'sales', ['record' => 'Record Refund']],
        // A price typed by hand, and a discount past the role's largest (Doc 16 Phase F2).
        'sales.pricing'      => ['Prices and Discounts', 'sales', ['override' => 'Change Prices by Hand', 'beyond' => 'Discount Beyond the Limit'], 'full'],
        // A customer's credit limit, and going past it (Doc 16 Phase G1).
        'sales.credit'       => ['Customer Credit', 'sales', ['manage' => 'Set Credit Limits', 'override' => 'Override Credit Limits'], 'full'],
        // Price lists (Doc 16 Phase F1).
        'sales.price_lists'  => ['Price Lists', 'sales', ['view' => self::VIEW, 'manage' => 'Add or Change'], 'full'],
        'sales.values'       => ['Sales Values', 'sales', ['view' => 'View Sales Values']],
        // The sales lists' Export (Doc 08 section 23).
        'sales.data'         => ['Sales Data', 'sales', ['export' => 'Export']],
        'sales.settings'     => ['Sales Settings', 'sales', self::APP_SETTINGS],

        'purchases.purchases'   => ['Purchases', 'purchases', [...self::DRAFTS, 'record' => 'Record', 'duplicate' => 'Record Exact Duplicates', 'void' => 'Void', 'delete' => 'Delete Draft', 'export' => 'Export']],
        'purchases.payments'    => ['Supplier Payments', 'purchases', self::PAYMENTS],
        'purchases.attachments' => ['Purchase Attachments', 'purchases', self::ATTACHMENTS],
        'purchases.values'      => ['Purchase Values', 'purchases', ['view' => 'View Purchase Values']],
        'purchases.settings'    => ['Purchase Settings', 'purchases', self::APP_SETTINGS],

        'expenses.expenses'    => ['Expenses', 'expenses', [...self::DRAFTS, 'record' => 'Record', 'duplicate' => 'Record Exact Duplicates', 'void' => 'Void', 'delete' => 'Delete Draft', 'export' => 'Export']],
        'expenses.categories'  => ['Expense Categories', 'expenses', ['view' => self::VIEW, 'manage' => 'Add or Change']],
        'expenses.payments'    => ['Expense Payments', 'expenses', self::PAYMENTS],
        'expenses.attachments' => ['Receipt Attachments', 'expenses', self::ATTACHMENTS],
        'expenses.values'      => ['Expense Values', 'expenses', ['view' => 'View Expense Values']],
        'expenses.settings'    => ['Expense Settings', 'expenses', self::APP_SETTINGS],

        // CRM (Doc 17 section 17.30): each phase adds its own - Phase A1 its settings, B1 leads and whose records are seen.
        'crm.leads'    => ['Leads', 'crm', ['view' => self::VIEW, 'manage' => 'Create and Edit', 'assign' => 'Assign Leads', 'reopen' => 'Reopen Unqualified or Archived', 'convert' => 'Convert Leads']],
        // Phase D1: opportunities - the stage they are at, and a probability other than the stage's, apart; D2a their ending.
        'crm.opportunities' => ['Opportunities', 'crm', ['view' => self::VIEW, 'manage' => 'Create and Edit', 'stage' => 'Change Stages', 'probability' => 'Change Probability', 'close' => 'Mark Won or Lost', 'reopen' => 'Reopen Won or Lost']],
        // Phase E1: activities - planning, changing, completing and cancelling them are Create and Edit.
        'crm.activities' => ['Activities', 'crm', ['view' => self::VIEW, 'manage' => 'Create and Edit']],
        // Phase F3a: e-mail from a lead, an opportunity or a contact the user sees.
        'crm.emails' => ['E-mail', 'crm', ['send' => 'Send E-mail']],
        // Without either, a user sees the CRM records they own (LeadVisibility).
        'crm.records'  => ['CRM Records', 'crm', ['team' => 'View Team Records', 'all' => 'View All CRM Records']],
        // Phase H1: CRM's reports on the Reports page, each with the view of what it counts besides.
        'crm.reports'  => ['CRM Reports', 'crm', ['view' => 'View CRM Reports']],
        // Phase I1: the lead assignment rules in Settings → CRM - and I2's scoring rules.
        'crm.rules'    => ['Assignment and Scoring Rules', 'crm', ['manage' => 'Manage Assignment and Scoring Rules']],
        'crm.settings' => ['CRM Settings', 'crm', self::APP_SETTINGS],

        // Point of Sale (Doc 18 section 18.37): each phase adds its own - Phase A1 its settings.
        'pos.settings' => ['POS Settings', 'pos', ['manage' => 'Manage POS Settings']],
        // Phase A2: registers.
        'pos.registers' => ['Registers', 'pos', ['view' => self::VIEW, 'manage' => 'Manage Registers']],
        // Phase B1: sessions; B2a, the supervisor's side.
        'pos.sessions' => ['Sessions', 'pos', [
            'view' => self::VIEW, 'open' => 'Open and Close Sessions', 'approve' => 'Approve Variances and Close Others\' Sessions', 'reopen' => 'Reopen Closed Sessions',
        ]],
        // Phase C1: the selling screen; C2, completing a sale; C3, discounts and price overrides - beyond Settings' limit, a manager's; D1, held orders.
        'pos.selling' => ['Selling', 'pos', [
            'open' => 'Open POS', 'sell' => 'Sell Items', 'discount' => 'Apply Discounts', 'override' => 'Override Prices', 'beyond' => 'Discount Beyond the Limit',
            'hold' => 'Hold and Resume Orders', 'cancel' => 'Cancel Held Orders', 'credit' => 'Create Credit Sales',
        ]],
        // Phase G1: the Orders page.
        'pos.orders' => ['Orders', 'pos', ['view' => self::VIEW]],
        // Phase C4: a receipt's copies after the first.
        'pos.receipts' => ['Receipts', 'pos', ['reprint' => 'Reprint Receipts']],
        // Phase E1: returns, and paying them back.
        'pos.returns' => ['Returns and Refunds', 'pos', ['view' => self::VIEW, 'process' => 'Process Returns', 'refund' => 'Process Refunds', 'alternative' => 'Use Alternative Refund Methods']],
        // Phase D2: a card or mobile payment waiting to be confirmed.
        'pos.payments' => ['Pending Payments', 'pos', ['confirm' => 'Confirm Pending Payments']],
        // Phase F1: cash moved into and out of a session's drawer - above Settings' limit, approved.
        'pos.cash' => ['Cash Movements', 'pos', ['view' => self::VIEW, 'move' => 'Record Cash Movements', 'approve' => 'Approve Cash Movements']],
        // Phase H1: POS's reports on the Reports page, each with the view of what it counts besides.
        'pos.reports' => ['POS Reports', 'pos', ['view' => 'View POS Reports']],

        // eCommerce (Doc 19 section 19.42): each phase adds its own - Phase A1 its storefronts, and Settings → eCommerce.
        'ecommerce.store'    => ['eCommerce', 'ecommerce', ['view' => 'View eCommerce', 'manage' => 'Manage Storefront']],
        // Phase A3: the storefronts' domains.
        'ecommerce.domains'  => ['Domains', 'ecommerce', ['manage' => 'Manage Domains']],
        // Phase B1: the catalog - its items published online; B2, its collections.
        'ecommerce.catalog'  => ['Catalog', 'ecommerce', ['view' => self::VIEW, 'publish' => 'Publish Products', 'manage' => 'Manage Categories and Collections']],
        // Phase C4a: a storefront's theme and branding - and, from Phase C5, its pages.
        'ecommerce.themes'   => ['Themes and Pages', 'ecommerce', ['manage' => 'Manage Themes and Pages']],
        // Phase D1: shipping zones and methods, and pickup points, in Settings → eCommerce.
        'ecommerce.shipping' => ['Shipping', 'ecommerce', ['manage' => 'Manage Shipping']],
        // Phase D2: payment methods without a gateway, in Settings → eCommerce.
        'ecommerce.payments' => ['Payment Methods', 'ecommerce', ['manage' => 'Manage Payment Methods']],
        // Phase F1: the business's online orders - the Orders page and each order's page; F2: confirming one, its invoice issued;
        // F4: holding one for review and releasing it, and cancelling one; F5: editing one before payment.
        'ecommerce.orders'   => ['Orders', 'ecommerce', ['view' => 'View Orders', 'edit' => 'Edit Orders', 'confirm' => 'Confirm Orders', 'hold' => 'Place Orders On Hold', 'cancel' => 'Cancel Orders']],
        // Phase G1: an order's shipments and its readiness for pickup.
        'ecommerce.fulfilment' => ['Fulfilment', 'ecommerce', ['manage' => 'Manage Fulfilment']],
        // Phase I1a: answering an order's return requests - approving or rejecting each.
        'ecommerce.returns' => ['Returns', 'ecommerce', ['process' => 'Process Returns']],
        // Phase I2a: refunding an order - from the order, or one of its received returns.
        'ecommerce.refunds' => ['Refunds', 'ecommerce', ['process' => 'Process Refunds']],
        // Phase H1: the Discounts page - discount codes.
        'ecommerce.discounts' => ['Discounts', 'ecommerce', ['manage' => 'Manage Discounts']],
        // Phase I4a: the Reviews page - publishing, rejecting and archiving customers' product reviews.
        'ecommerce.reviews' => ['Reviews', 'ecommerce', ['moderate' => 'Moderate Reviews']],
        // Phase J3: eCommerce's reports on the Reports page, each with the view of what it counts besides - and their data taken away as CSV or Excel.
        'ecommerce.reports' => ['eCommerce Reports', 'ecommerce', ['view' => 'View eCommerce Reports', 'export' => 'Export eCommerce Data']],
        'ecommerce.settings' => ['eCommerce Settings', 'ecommerce', self::APP_SETTINGS],

        // Customer Subscriptions (Doc 20 section 20.37): each phase adds its own - Phase A1 viewing the app, its plans and
        // their prices, and Settings → Customer Subscriptions; Phase B1 making subscriptions and activating them; B2 an active one's details;
        // C1 recurring invoices made by hand; D1 a trial cancelled; D2b a change that credits its customer; E1 a cancellation scheduled;
        // E2a an active one paused and resumed; F1 usage recorded, and approved, rejected or reversed; F3 usage imported from a CSV file.
        'subscriptions.subscriptions' => ['Subscriptions', 'subscriptions', ['view' => 'View Subscriptions', 'create' => 'Create Subscriptions', 'activate' => 'Activate Subscriptions', 'edit' => 'Edit Active Subscriptions', 'change_plan' => 'Change Plans', 'pause' => 'Pause and Resume', 'renew' => 'Renew Subscriptions', 'schedule_cancellation' => 'Schedule Cancellation', 'cancel' => 'Cancel Immediately']],
        'subscriptions.invoices'      => ['Recurring Invoices', 'subscriptions', ['generate' => 'Generate Invoices']],
        'subscriptions.credits'       => ['Credits and Refunds', 'subscriptions', ['process' => 'Process Credits and Refunds']],
        'subscriptions.usage'         => ['Usage', 'subscriptions', ['record' => 'Record Usage', 'approve' => 'Approve Usage', 'import' => 'Import Usage']],
        'subscriptions.plans'         => ['Plans', 'subscriptions', ['manage' => 'Manage Plans', 'pricing' => 'Manage Pricing']],
        // Doc 20 Phase J1: its reports (20.35), and their data taken away as CSV or Excel.
        'subscriptions.reports'       => ['Subscription Reports', 'subscriptions', ['view' => 'View Subscription Reports', 'export' => 'Export Subscription Data']],
        'subscriptions.settings'      => ['Customer Subscriptions Settings', 'subscriptions', self::APP_SETTINGS],

        // Marketing (Doc 21 section 21.36): each phase adds its own - Phase A1 viewing the app, a contact's consent
        // recorded and withdrawn, and Settings → Marketing, Loyalty and Engagement.
        'marketing.marketing' => ['Marketing', 'marketing', ['view' => 'View Marketing']],
        // Doc 21 Phase C2a: campaigns. Send Campaigns comes with their sending (Phase C3).
        'marketing.campaigns' => ['Campaigns', 'marketing', ['create' => 'Create Campaigns', 'schedule' => 'Schedule Campaigns', 'approve' => 'Approve Campaigns', 'send' => 'Send Campaigns']],
        // Doc 21 Phase B1: customer groups, and the audiences to come.
        'marketing.audiences' => ['Audiences', 'marketing', ['manage' => 'Manage Audiences']],
        // Doc 21 Phase C1a: e-mail templates.
        'marketing.templates' => ['Templates', 'marketing', ['manage' => 'Manage Templates']],
        // Doc 21 Phase E1: engagement journeys (21.19).
        'marketing.journeys'  => ['Journeys', 'marketing', ['manage' => 'Manage Journeys']],
        // Doc 21 Phase I1a: the feedback customers gave, and asking them for it (21.29).
        'marketing.feedback'  => ['Feedback', 'marketing', ['view' => 'View Feedback', 'ask' => 'Ask for Feedback']],
        // Doc 21 Phase B4a: importing marketing contacts with their consent.
        'marketing.consent'   => ['Consent', 'marketing', ['manage' => 'Manage Consent', 'import' => 'Import Marketing Contacts']],
        'marketing.suppression' => ['Suppression List', 'marketing', ['remove' => 'Remove Suppression']],
        // Doc 21 Phase J1: Marketing's reports (21.35), and taking their data away.
        'marketing.reports'   => ['Marketing Reports', 'marketing', ['view' => 'View Marketing Reports', 'export' => 'Export Marketing Data']],
        'marketing.settings'  => ['Marketing Settings', 'marketing', self::APP_SETTINGS],

        // Loyalty (Doc 21 section 21.36): Phase F1a viewing the app, and its programmes. Adjust Loyalty
        // Points comes with the point ledger (Phase F2a), Redeem points manually with redeeming (Phase G).
        'loyalty.loyalty'    => ['Loyalty', 'loyalty', ['view' => 'View Loyalty']],
        'loyalty.programmes' => ['Loyalty Programmes', 'loyalty', ['manage' => 'Manage Loyalty Programmes']],
        'loyalty.members'    => ['Loyalty Members', 'loyalty', ['manage' => 'Manage Loyalty Members']],
        'loyalty.points'     => ['Loyalty Points', 'loyalty', ['adjust' => 'Adjust Loyalty Points', 'redeem' => 'Redeem Points Manually']],
        // Doc 21 Phase G1a: coupons, seen by those who see Loyalty.
        'loyalty.coupons'    => ['Loyalty Coupons', 'loyalty', ['manage' => 'Manage Coupons']],
        // Doc 21 Phase H1a: gift cards, seen by those who see Loyalty - their whole codes by those who manage them.
        'loyalty.gift_cards' => ['Loyalty Gift Cards', 'loyalty', ['manage' => 'Manage Gift Cards']],
        // Doc 21 Phase H3a: referral programmes and referrers, seen by those who see Loyalty.
        'loyalty.referrals'  => ['Loyalty Referrals', 'loyalty', ['manage' => 'Manage Referrals']],
        // Doc 21 Phase J3a: Loyalty's reports (21.35), apart from Marketing's as either app may be used alone, and taking their data away.
        'loyalty.reports'    => ['Loyalty Reports', 'loyalty', ['view' => 'View Loyalty Reports', 'export' => 'Export Loyalty Data']],
    ];

    /**
     * Groups whose Confirm does not need their Edit: online orders (Doc 19
     * section 19.42 lists Confirm Orders and Edit Orders apart - Phase F5).
     */
    private const CONFIRMED_ALONE = ['ecommerce.orders'];

    /** The groups whose records carry their app's values: anything but viewing one needs them. */
    private const VALUED = [
        'sales.quotations', 'sales.proformas', 'sales.orders', 'sales.invoices', 'sales.payments', 'sales.advances', 'sales.credit_notes', 'sales.refunds',
        'purchases.purchases', 'purchases.payments',
        'expenses.expenses', 'expenses.payments',
    ];

    /** What a permission needs besides its group's View (and Edit Draft, for Issue and Record). */
    private const REQUIRES = [
        // A form or a file holds what it changes: a contact's tax details, an item's purchase price, an account's balance and numbers.
        'contacts.create'            => ['taxes.view'],
        'contacts.edit'              => ['taxes.view'],
        'contacts.import'            => ['taxes.view'],
        // Merging one contact into another (Doc 17 Phase C3) edits the one kept and archives the other.
        'contacts.merge'             => ['contacts.edit'],
        'items.create'               => ['items.costs'],
        'items.edit'                 => ['items.costs'],
        'items.import'               => ['items.costs'],
        'payment_accounts.create'    => ['payment_accounts.balances', 'payment_accounts.details'],
        'payment_accounts.edit'      => ['payment_accounts.balances', 'payment_accounts.details'],
        'payment_accounts.transfer'  => ['payment_accounts.balances'],
        'payment_accounts.export'    => ['payment_accounts.balances'],
        'settings.currency_tax'      => ['taxes.view'],
        // The Activity Log writes down what was changed and paid - amounts, prices, balances, numbers and tax details as they were.
        'settings.audit'             => [
            'items.costs', 'payment_accounts.balances', 'payment_accounts.details', 'taxes.view',
            'sales.values.view', 'purchases.values.view', 'expenses.values.view',
        ],

        'sales.quotations.create'    => ['contacts.view', 'items.view'],
        'sales.proformas.create'     => ['contacts.view', 'items.view'],
        'sales.orders.create'        => ['contacts.view', 'items.view'],
        'sales.orders.amend'         => ['sales.orders.edit'],
        'sales.orders.invoice_beyond' => ['sales.invoices.create'],
        'sales.deliveries.create'    => ['sales.orders.view'],
        'sales.returns.create'       => ['sales.orders.view'],
        'sales.invoices.create'      => ['contacts.view', 'items.view'],
        'sales.credit_notes.create'  => ['sales.invoices.view'],
        'sales.payments.record'      => ['sales.invoices.view', 'payment_accounts.view'],
        'sales.payments.reverse'     => ['payment_accounts.view'],
        'sales.advances.record'      => ['contacts.view', 'payment_accounts.view'],
        'sales.advances.apply'       => ['sales.invoices.view'],
        'sales.advances.reverse'     => ['payment_accounts.view'],
        // A customer's credit is told in amounts: what they owe against their limit.
        'sales.credit.manage'        => ['contacts.view', 'sales.values.view'],
        'sales.credit.override'      => ['sales.values.view'],
        'sales.refunds.record'       => ['sales.credit_notes.view', 'payment_accounts.view'],
        'sales.settings.manage'      => ['settings.view'],
        'sales.data.export'          => ['sales.values.view'],
        // Converting a lead (Doc 17 Phase C1) finds or makes its contact; a new one needs contacts.create besides.
        'crm.leads.convert'          => ['crm.leads.manage', 'contacts.view'],
        // An opportunity is for one of the business's contacts (Phase D1).
        'crm.opportunities.manage'   => ['contacts.view'],
        // CRM's reports are on the Reports page (Phase H1).
        'crm.reports.view'           => ['reports.view'],
        // Its rules are in Settings → CRM (Phase I1).
        'crm.rules.manage'           => ['settings.view'],
        // Doc 18 Phase A1: the walk-in customer is chosen among the contacts.
        'pos.settings.manage'        => ['settings.view', 'contacts.view'],
        'pos.registers.manage'       => ['pos.registers.view'],
        'pos.sessions.open'          => ['pos.sessions.view'],
        'pos.sessions.approve'       => ['pos.sessions.view'],
        'pos.sessions.reopen'        => ['pos.sessions.view'],
        // Phase C1: one sells in one's own open session, to a customer chosen among the contacts.
        'pos.selling.open'           => ['pos.sessions.open', 'contacts.view'],
        'pos.selling.sell'           => ['pos.selling.open'],
        'pos.selling.discount'       => ['pos.selling.open'],
        'pos.selling.override'       => ['pos.selling.open'],
        'pos.selling.beyond'         => ['pos.selling.discount'],
        'pos.selling.hold'           => ['pos.selling.open'],
        'pos.selling.cancel'         => ['pos.selling.hold'],
        'pos.selling.credit'         => ['pos.selling.sell'],
        'pos.receipts.reprint'       => ['pos.selling.open'],
        'pos.payments.confirm'       => ['pos.sessions.view'],
        'pos.returns.process'        => ['pos.selling.open', 'pos.returns.view'],
        'pos.returns.view'           => ['pos.sessions.view'],
        'pos.orders.view'            => ['pos.sessions.view'],
        'pos.returns.refund'         => ['pos.returns.process'],
        'pos.returns.alternative'    => ['pos.returns.refund'],
        'pos.cash.view'              => ['pos.sessions.view'],
        'pos.cash.move'              => ['pos.selling.open', 'pos.cash.view'],
        'pos.cash.approve'           => ['pos.sessions.view', 'pos.cash.view'],
        // Phase H1: its reports are on the Reports page.
        'pos.reports.view'           => ['reports.view'],
        // Doc 19 Phase A1: its settings are in Settings → eCommerce.
        'ecommerce.settings.manage'  => ['settings.view'],
        // Phase A3: a storefront's domains, on the Storefronts page.
        'ecommerce.domains.manage'   => ['ecommerce.store.view'],
        // Phase B1: the catalog lists the items for sale.
        'ecommerce.catalog.view'     => ['ecommerce.store.view', 'items.view'],
        // Phase C4a: a storefront's theme, on the Storefronts page.
        'ecommerce.themes.manage'    => ['ecommerce.store.view'],
        // Phase D1: shipping is in Settings → eCommerce.
        'ecommerce.shipping.manage'  => ['settings.view', 'ecommerce.store.view'],
        // Phase D2: and so are its payment methods.
        'ecommerce.payments.manage'  => ['settings.view', 'ecommerce.store.view'],
        // Phase F1: the Orders page filters by storefront.
        'ecommerce.orders.view'      => ['ecommerce.store.view'],
        // Phase G1: an order's shipments are on its page.
        'ecommerce.fulfilment.manage' => ['ecommerce.orders.view'],
        // Phase I1a: returns are listed with the orders, under View Orders.
        'ecommerce.returns.process'  => ['ecommerce.orders.view'],
        // Phase I2a: refunds are made from an order's page and its returns, under View Orders.
        'ecommerce.refunds.process'  => ['ecommerce.orders.view'],
        // Phase H1: the Discounts page sits in eCommerce.
        'ecommerce.discounts.manage' => ['ecommerce.store.view'],
        // Phase I4a: the Reviews page sits in eCommerce too.
        'ecommerce.reviews.moderate' => ['ecommerce.store.view'],
        // Phase J3: eCommerce's reports are on the Reports page - and their data leaves with Reports' Export too.
        'ecommerce.reports.view'     => ['reports.view', 'ecommerce.store.view'],
        'ecommerce.reports.export'   => ['reports.export'],
        // Doc 20 Phase A1: a plan is made of items; its prices are set with its other terms.
        'subscriptions.plans.manage'    => ['subscriptions.subscriptions.view', 'items.view'],
        'subscriptions.plans.pricing'   => ['subscriptions.plans.manage'],
        'subscriptions.settings.manage' => ['settings.view'],
        // Phase B1: a subscription is a customer's; one activated is looked at first.
        'subscriptions.subscriptions.create'   => ['subscriptions.subscriptions.view', 'contacts.view'],
        'subscriptions.subscriptions.activate' => ['subscriptions.subscriptions.view'],
        // Phase B2: an active subscription's details - its terms as activated.
        'subscriptions.subscriptions.edit'     => ['subscriptions.subscriptions.view'],
        // Phase C1: a subscription's invoice made by hand, as the schedule makes it.
        'subscriptions.invoices.generate'      => ['subscriptions.subscriptions.view'],
        // Phase D1: a trial cancelled, with why.
        'subscriptions.subscriptions.cancel'   => ['subscriptions.subscriptions.view'],
        // Phase E1: a cancellation as its period ends or on a day chosen - and withdrawn.
        'subscriptions.subscriptions.schedule_cancellation' => ['subscriptions.subscriptions.view'],
        // Phase E2a: an active subscription paused, its billing stopped or continued meanwhile - and resumed.
        'subscriptions.subscriptions.pause'    => ['subscriptions.subscriptions.view'],
        // Phase E3a: an active subscription moved to another plan - today, on a day chosen or at its next renewal.
        'subscriptions.subscriptions.change_plan' => ['subscriptions.subscriptions.view'],
        // Phase E4b: a subscription's next term confirmed by hand, that withdrawn, and how it is renewed changed.
        'subscriptions.subscriptions.renew'    => ['subscriptions.subscriptions.view'],
        // Phase D2b: a change lowering a subscription today credits its customer on a credit note.
        'subscriptions.credits.process'        => ['subscriptions.subscriptions.view'],
        // Phase F1: a subscription's usage recorded - approved at once under Approve Usage, else waiting for it.
        'subscriptions.usage.record'           => ['subscriptions.subscriptions.view'],
        'subscriptions.usage.approve'          => ['subscriptions.subscriptions.view'],
        // Phase F3: a file's usage, each row recorded as Record Usage records it.
        'subscriptions.usage.import'           => ['subscriptions.usage.record'],
        // Doc 20 Phase J1: its reports need Reports' View and the subscriptions they count; their export Reports' Export.
        'subscriptions.reports.view'           => ['reports.view', 'subscriptions.subscriptions.view'],
        'subscriptions.reports.export'         => ['reports.export'],
        // Doc 21 Phase A1: consent is changed on a contact's page; Marketing's settings are among Settings.
        'marketing.consent.manage'   => ['marketing.marketing.view', 'contacts.view'],
        // Doc 21 Phase B4a: it records consent, and adds contacts as Contacts' import does.
        'marketing.consent.import'   => ['marketing.consent.manage', 'contacts.import'],
        'marketing.settings.manage'  => ['settings.view'],
        'marketing.suppression.remove' => ['marketing.marketing.view'],
        'marketing.audiences.manage' => ['marketing.marketing.view', 'contacts.view'],
        'marketing.templates.manage' => ['marketing.marketing.view'],
        'marketing.journeys.manage'  => ['marketing.marketing.view'],
        // Doc 21 Phase I1a: a customer is asked by their name, about what they bought.
        'marketing.feedback.view'    => ['marketing.marketing.view'],
        'marketing.feedback.ask'     => ['contacts.view'],
        // Doc 21 Phase J1: its reports are on the Reports page - and their data leaves with Reports' Export too.
        'marketing.reports.view'     => ['reports.view', 'marketing.marketing.view'],
        'marketing.reports.export'   => ['reports.export'],
        'marketing.campaigns.create'   => ['marketing.marketing.view'],
        'marketing.campaigns.schedule' => ['marketing.marketing.view'],
        'marketing.campaigns.approve'  => ['marketing.marketing.view'],
        'marketing.campaigns.send'     => ['marketing.marketing.view'],
        // Doc 21 Phase F1a: a programme is changed on its page.
        'loyalty.programmes.manage'    => ['loyalty.loyalty.view'],
        'loyalty.members.manage'       => ['loyalty.loyalty.view'],
        'loyalty.points.adjust'        => ['loyalty.loyalty.view'],
        'loyalty.points.redeem'        => ['loyalty.loyalty.view'],
        'loyalty.coupons.manage'       => ['loyalty.loyalty.view'],
        'loyalty.gift_cards.manage'    => ['loyalty.loyalty.view'],
        'loyalty.referrals.manage'     => ['loyalty.loyalty.view'],
        // Doc 21 Phase J3a: its reports are on the Reports page, as Marketing's are.
        'loyalty.reports.view'         => ['reports.view', 'loyalty.loyalty.view'],
        'loyalty.reports.export'       => ['reports.export'],
        'purchases.purchases.create' => ['contacts.view', 'items.view'],
        'purchases.purchases.duplicate' => ['purchases.purchases.record'],
        'purchases.payments.record'  => ['purchases.purchases.view', 'payment_accounts.view'],
        'purchases.payments.reverse' => ['payment_accounts.view'],
        'purchases.settings.manage'  => ['settings.view'],
        'expenses.expenses.create'   => ['contacts.view', 'expenses.categories.view'],
        'expenses.expenses.duplicate' => ['expenses.expenses.record'],
        'expenses.payments.record'   => ['expenses.expenses.view', 'payment_accounts.view'],
        'expenses.payments.reverse'  => ['payment_accounts.view'],
        'expenses.settings.manage'   => ['settings.view'],
    ];

    /** The default role templates (Doc 12 section 11): key => [name, description]. */
    public const TEMPLATES = [
        'owner'         => ['Business Owner', 'Full Workspace, security, subscription and ownership access.'],
        'administrator' => ['Administrator', 'Full operational and Settings access, except ownership transfer.'],
        'manager'       => ['Manager', 'Operational management, Dashboard and Reports access, without ownership or security administration.'],
        'sales_user'    => ['Sales User', 'Contacts, Items and permitted Sales actions.'],
        'purchase_user' => ['Purchase User', 'Supplier Contacts, Items and permitted Purchase actions.'],
        'expense_user'  => ['Expense User', 'Permitted Expense creation, recording and payment actions.'],
        'finance_user'  => ['Finance User', 'Payment Accounts, payments, tax information and permitted financial reports.'],
        'view_only'     => ['View Only', 'Read-only access to selected applications, records and Locations.'],
    ];

    /**
     * The templates apps bring (section 11: "Activated applications can add
     * additional role templates"), added as the app is first turned on
     * (DefaultRoles): key => [name, description, app family].
     */
    public const APP_TEMPLATES = [
        'crm_user'          => ['CRM User', 'Their own leads, opportunities and activities.', 'crm'],
        'cashier'           => ['Cashier', 'Sales, returns and cash at the till, in their own Point of Sale sessions.', 'pos'],
        'ecommerce_user'    => ['eCommerce User', 'Online orders, their fulfilment and returns.', 'ecommerce'],
        'subscription_user' => ['Subscription User', "Customers' subscriptions, their changes, usage and invoices.", 'subscriptions'],
        'marketing_user'    => ['Marketing User', 'Campaigns, audiences, templates, journeys and feedback.', 'marketing'],
        'loyalty_user'      => ['Loyalty User', 'Loyalty members, redeeming their points, and referrals.', 'loyalty'],
    ];

    /** Templates that hold every permission, apps turned on later included. */
    public const FULL_ACCESS_TEMPLATES = ['owner', 'administrator'];

    /**
     * Every permission of the Core Workspace and of $families' apps.
     *
     * @param  list<string>|null  $families  null for every app's
     * @return list<string>
     */
    public static function keys(?array $families = null): array
    {
        $keys = [];

        foreach (self::GROUPS as $group => $definition) {
            if (self::offered($definition, $families)) {
                foreach (array_keys($definition[2]) as $action) {
                    $keys[] = "{$group}.{$action}";
                }
            }
        }

        return $keys;
    }

    /**
     * Whether a group counts among $families' (null: every app's): the Core
     * Workspace's always, an app's while it is on - and a full edition's
     * group only with "{family}:full" among them (WorkspaceApps::permissionFamilies).
     */
    private static function offered(array $definition, ?array $families): bool
    {
        $family  = $definition[1];
        $edition = $definition[3] ?? null;

        return $family === null || $families === null
            || (in_array($family, $families, true) && ($edition === null || in_array("{$family}:{$edition}", $families, true)));
    }

    public static function exists(string $permission): bool
    {
        return in_array($permission, self::keys(), true);
    }

    /** The app a permission belongs to, null for the Core Workspace's. */
    public static function familyOf(string $permission): ?string
    {
        return self::GROUPS[self::groupOf($permission)][1] ?? null;
    }

    /**
     * What $permission needs, its own needs followed through: "sales.invoices.issue"
     * needs sales.invoices.view and sales.invoices.edit.
     *
     * @return list<string>
     */
    public static function requires(string $permission): array
    {
        return array_values(array_diff(self::expand([$permission]), [$permission]));
    }

    /**
     * $permissions with everything they need, known ones only, in catalogue order.
     *
     * @param  list<string>  $permissions
     * @return list<string>
     */
    public static function expand(array $permissions): array
    {
        $held  = [];
        $queue = array_values(array_filter($permissions, [self::class, 'exists']));

        while ($queue) {
            $permission = array_shift($queue);

            if (isset($held[$permission])) {
                continue;
            }

            $held[$permission] = true;
            $queue             = [...$queue, ...self::directNeeds($permission)];
        }

        return array_values(array_filter(self::keys(), fn (string $key) => isset($held[$key])));
    }

    /**
     * The templates $families' apps bring.
     *
     * @param  list<string>  $families
     * @return list<string>
     */
    public static function appTemplates(array $families): array
    {
        return array_keys(array_filter(self::APP_TEMPLATES, fn (array $template) => in_array($template[2], $families, true)));
    }

    /**
     * The role a business with $families' apps on gets from $template, a
     * default one or an app's.
     *
     * @param  list<string>  $families
     * @return array{name: string, description: string, full_access: bool, permissions: list<string>}
     */
    public static function roleFrom(string $template, array $families): array
    {
        [$name, $description] = self::TEMPLATES[$template] ?? self::APP_TEMPLATES[$template];

        return [
            'name'        => $name,
            'description' => $description,
            'full_access' => in_array($template, self::FULL_ACCESS_TEMPLATES, true),
            'permissions' => self::forTemplate($template, $families),
        ];
    }

    /**
     * A template's permissions among the Core Workspace's and $families' -
     * an app turned on later gives a role nothing until someone grants it
     * (Doc 12 section 15). The full-access templates hold ALL instead.
     *
     * @param  list<string>  $families
     * @return list<string>
     */
    public static function forTemplate(string $template, array $families): array
    {
        if (in_array($template, self::FULL_ACCESS_TEMPLATES, true)) {
            return [];
        }

        $available = self::keys($families);

        $chosen = match ($template) {
            // Everything but Settings, the business's and the apps'.
            'manager' => array_filter($available, fn (string $key) => self::groupOf($key) !== 'settings' && ! str_ends_with(self::groupOf($key), '.settings')),

            'sales_user' => [
                'dashboard.view', 'contacts.view', 'contacts.create', 'contacts.edit', 'items.view', 'documents.view',
                ...self::actionsOf('sales.quotations', ['view', 'create', 'edit', 'send', 'cancel', 'delete']),
                ...self::actionsOf('sales.proformas', ['view', 'create', 'edit', 'send', 'cancel', 'delete']),
                ...self::actionsOf('sales.orders', ['view', 'create', 'edit', 'confirm', 'send', 'cancel', 'delete']),
                ...self::actionsOf('sales.deliveries', ['view', 'create', 'edit', 'deliver']),
                ...self::actionsOf('sales.returns', ['view', 'create', 'edit']),
                'sales.pricing.override',
                ...self::actionsOf('sales.invoices', ['view', 'create', 'edit', 'issue', 'send', 'delete']),
                'sales.payments.view', 'sales.payments.record', 'sales.credit_notes.view',
                ...self::actionsOf('sales.advances', ['view', 'record', 'apply']),
                // Their own leads (Doc 17 Phase B1).
                'crm.leads.view', 'crm.leads.manage', 'crm.leads.convert',
                // And their opportunities (Phase D1), won or lost (D2a), without a probability of their own or reopening.
                'crm.opportunities.view', 'crm.opportunities.manage', 'crm.opportunities.stage', 'crm.opportunities.close',
                // And their activities (Phase E1), and e-mail from their records (F3a).
                'crm.activities.view', 'crm.activities.manage', 'crm.emails.send',
            ],

            'purchase_user' => [
                'dashboard.view', 'contacts.view', 'contacts.create', 'contacts.edit', 'items.view', 'items.costs', 'documents.view',
                ...self::actionsOf('purchases.purchases', ['view', 'create', 'edit', 'record', 'delete']),
                'purchases.payments.view', 'purchases.payments.record', 'purchases.attachments.view', 'purchases.attachments.manage',
            ],

            'expense_user' => [
                'dashboard.view', 'contacts.view', 'documents.view',
                ...self::actionsOf('expenses.expenses', ['view', 'create', 'edit', 'record', 'delete']),
                'expenses.categories.view', 'expenses.payments.view', 'expenses.payments.record',
                'expenses.attachments.view', 'expenses.attachments.manage',
            ],

            'finance_user' => [
                'dashboard.view', 'contacts.view', 'documents.view', 'reports.view', 'reports.export', 'taxes.view',
                ...self::actionsOf('payment_accounts', ['view', 'create', 'edit', 'activate', 'transfer', 'export', 'balances', 'details']),
                'sales.invoices.view', 'sales.credit_notes.view', 'sales.payments.view', 'sales.payments.record', 'sales.payments.reverse', 'sales.refunds.record',
                ...self::actionsOf('sales.advances', ['view', 'record', 'apply', 'reverse']),
                // Credit control is finance's (Doc 16 Phase G1).
                'sales.credit.manage', 'sales.credit.override',
                'purchases.purchases.view', 'purchases.payments.view', 'purchases.payments.record', 'purchases.payments.reverse',
                'expenses.expenses.view', 'expenses.payments.view', 'expenses.payments.record', 'expenses.payments.reverse',
            ],

            // The roles apps bring. A CRM user follows up their own records, as a Sales User does.
            'crm_user' => [
                'dashboard.view', 'contacts.view', 'contacts.create', 'contacts.edit', 'items.view',
                'crm.leads.view', 'crm.leads.manage', 'crm.leads.convert',
                ...self::actionsOf('crm.opportunities', ['view', 'manage', 'stage', 'close']),
                'crm.activities.view', 'crm.activities.manage', 'crm.emails.send',
            ],

            // Paying a return back, prices by hand and variances are a supervisor's.
            'cashier' => [
                'dashboard.view', 'contacts.view', 'items.view', 'pos.registers.view',
                ...self::actionsOf('pos.sessions', ['view', 'open']),
                ...self::actionsOf('pos.selling', ['open', 'sell', 'discount', 'hold']),
                'pos.orders.view', 'pos.receipts.reprint', 'pos.returns.view', 'pos.returns.process', 'pos.cash.view', 'pos.cash.move',
            ],

            'ecommerce_user' => [
                'dashboard.view', 'contacts.view', 'items.view', 'ecommerce.store.view', 'ecommerce.catalog.view',
                ...self::actionsOf('ecommerce.orders', ['view', 'edit', 'confirm', 'hold']),
                'ecommerce.fulfilment.manage', 'ecommerce.returns.process',
            ],

            'subscription_user' => [
                'dashboard.view', 'contacts.view', 'items.view',
                ...self::actionsOf('subscriptions.subscriptions', ['view', 'create', 'activate', 'edit', 'change_plan', 'renew']),
                'subscriptions.invoices.generate', 'subscriptions.usage.record',
            ],

            // A campaign that has to be approved is approved by someone else.
            'marketing_user' => [
                'dashboard.view', 'contacts.view', 'marketing.marketing.view',
                ...self::actionsOf('marketing.campaigns', ['create', 'schedule', 'send']),
                'marketing.audiences.manage', 'marketing.templates.manage', 'marketing.journeys.manage',
                'marketing.feedback.view', 'marketing.feedback.ask', 'marketing.consent.manage', 'marketing.reports.view',
            ],

            'loyalty_user' => [
                'dashboard.view', 'contacts.view', 'loyalty.loyalty.view', 'loyalty.members.manage', 'loyalty.points.redeem', 'loyalty.referrals.manage',
            ],

            // Every View, Settings and the apps' settings aside.
            'view_only' => array_filter($available, fn (string $key) => str_ends_with($key, '.view') && self::groupOf($key) !== 'settings'),

            default => [],
        };

        return self::expand(array_values(array_intersect($chosen, $available)));
    }

    /**
     * The groups a role shows for $families' apps, as the role editor draws
     * them: each permission with its label and what it needs.
     *
     * @param  list<string>  $families
     * @return list<array{key: string, label: string, family: string|null, permissions: list<array{key: string, label: string, requires: list<string>}>}>
     */
    public static function groups(array $families): array
    {
        $groups = [];

        foreach (self::GROUPS as $group => $definition) {
            [$label, $family, $actions] = $definition;

            if (! self::offered($definition, $families)) {
                continue;
            }

            $groups[] = [
                'key'         => $group,
                'label'       => $label,
                'family'      => $family,
                'permissions' => array_map(fn (string $action) => [
                    'key'      => "{$group}.{$action}",
                    'label'    => $actions[$action],
                    'requires' => self::requires("{$group}.{$action}"),
                ], array_keys($actions)),
            ];
        }

        return $groups;
    }

    /**
     * The permission groups app $family brings to roles (Doc 13 section 6),
     * by their labels: "Quotations", "Invoices", "Sales Values"…
     *
     * @return list<string>
     */
    public static function groupLabelsOf(string $family): array
    {
        return array_values(array_map(fn (array $group) => $group[0], array_filter(self::GROUPS, fn (array $group) => $group[1] === $family)));
    }

    /** A permission's label as one line of the Activity Log: "Invoices: Issue". */
    public static function label(string $permission): string
    {
        $group  = self::groupOf($permission);
        $action = substr($permission, strlen($group) + 1);

        return isset(self::GROUPS[$group][2][$action]) ? self::GROUPS[$group][0].': '.self::GROUPS[$group][2][$action] : $permission;
    }

    /** @return list<string> */
    private static function directNeeds(string $permission): array
    {
        $group   = self::groupOf($permission);
        $action  = substr($permission, strlen($group) + 1);
        $actions = self::GROUPS[$group][2];
        $needs   = self::REQUIRES[$permission] ?? [];

        if ($action !== 'view' && isset($actions['view'])) {
            $needs[] = "{$group}.view";
        }

        if (in_array($action, ['issue', 'record', 'confirm', 'deliver'], true) && isset($actions['edit']) && ! in_array($group, self::CONFIRMED_ALONE, true)) {
            $needs[] = "{$group}.edit";
        }

        if ($action !== 'view' && in_array($group, self::VALUED, true)) {
            $needs[] = self::GROUPS[$group][1].'.values.view';
        }

        return $needs;
    }

    /** "sales.invoices.issue" is in group sales.invoices; "contacts.view" in contacts. */
    private static function groupOf(string $permission): string
    {
        return substr($permission, 0, (int) strrpos($permission, '.'));
    }

    /** @return list<string> */
    private static function actionsOf(string $group, array $actions): array
    {
        return array_map(fn (string $action) => "{$group}.{$action}", $actions);
    }
}
