<?php

namespace Database\Seeders;

use App\Enums\Edition;
use App\Models\Billing\Package;
use App\Models\Frontend\AppCategory;
use App\Models\Frontend\AppDependency;
use App\Models\Frontend\Application;
use App\Models\Frontend\MenuItem;
use App\Models\User\Workspace;
use App\Services\User\Apps\ProvisionWorkspaceApps;
use Illuminate\Database\Seeder;

/**
 * The starting app catalog (Doc 01 sections 3, 5, 6 and 7): the Apps Center's
 * categories and apps, which plan includes which app, what apps need from each
 * other, and the business sidebar.
 *
 * An app is available once it is built, and coming soon until then - the Full
 * editions of Purchases and Expenses (LITE_ONLY) and Inventory among those.
 * The website and the Apps Center show these words as they are, so what an
 * available app is said to do, it does.
 *
 * Which apps sit in Standard and which only in Premium is a starting point -
 * Doc 01 leaves it open - and is changed in the admin panel's Package Access.
 *
 * Safe to run again, including on a live server
 * (php artisan db:seed --class=AppCatalogSeeder): it makes what is missing,
 * brings its own earlier words up to date, never overwrites what an admin has
 * changed, and finishes by giving existing businesses their plan's Lite apps
 * where they have no row yet.
 */
class AppCatalogSeeder extends Seeder
{
    /** family => [name, icon, lite name or null, status, standard?, description] by category */
    private const CATALOG = [
        'Sales & Commerce' => ['icon' => 'shopping-bag', 'apps' => [
            'sales'            => ['Sales', 'receipt', 'Sales Lite', 'available', true, 'Quotations, proforma invoices, invoices and sales orders.'],
            'crm'              => ['CRM', 'contact', null, 'available', true, 'Leads, deals and the pipeline that turns them into customers.'],
            'pos'              => ['Point of Sale', 'scan-barcode', null, 'available', true, 'Sell over the counter, with receipts and cash sessions.'],
            'ecommerce'        => ['eCommerce', 'shopping-cart', null, 'available', false, 'An online store that shares your items, prices and customers.'],
            'subscriptions'    => ['Subscriptions', 'repeat', null, 'available', false, 'Recurring plans and automatic invoicing.'],
            'marketing'        => ['Marketing', 'megaphone', null, 'available', false, 'Campaigns and audiences built from your contacts.'],
            'loyalty'          => ['Loyalty', 'gift', null, 'available', false, 'Points and rewards for returning customers.'],
            'business-profile' => ['Digital Business Profile', 'id-card', null, 'coming_soon', true, 'A public page for your business.'],
        ]],
        'Finance & Accounting' => ['icon' => 'landmark', 'apps' => [
            'expenses'       => ['Expenses', 'wallet', 'Expenses Lite', 'available', true, 'Record spending by category, with its receipts.'],
            'accounting'     => ['Accounting', 'book-open', null, 'coming_soon', false, 'Ledgers, journals and financial statements.'],
            'banking'        => ['Banking', 'building-2', null, 'coming_soon', true, 'Bank feeds and reconciliation.'],
            'tax-management' => ['Tax Management', 'percent', null, 'coming_soon', true, 'Tax returns and filings for your country.'],
            'budgets'        => ['Budgets', 'piggy-bank', null, 'coming_soon', false, 'Plan spending and track it against actuals.'],
            'cash-flow'      => ['Cash Flow Planning', 'trending-up', null, 'coming_soon', false, 'Forecast what comes in and goes out.'],
        ]],
        'Purchasing & Inventory' => ['icon' => 'boxes', 'apps' => [
            'purchases'     => ['Purchases', 'shopping-basket', 'Purchases Lite', 'available', true, 'Supplier bills, the payments you make, and what you still owe.'],
            'inventory'     => ['Inventory', 'package', null, 'coming_soon', true, 'Stock levels, movements and adjustments.'],
            'warehouses'    => ['Warehouses', 'warehouse', null, 'coming_soon', false, 'Stock across several warehouses, with transfers.'],
            'barcode'       => ['Barcode', 'barcode', null, 'coming_soon', true, 'Scan items in and out.'],
            'manufacturing' => ['Manufacturing', 'factory', null, 'coming_soon', false, 'Bills of materials and production orders.'],
            'quality'       => ['Quality', 'badge-check', null, 'coming_soon', false, 'Inspections and quality checks.'],
            'assets'        => ['Assets', 'archive', null, 'coming_soon', false, 'Fixed assets and depreciation.'],
            'maintenance'   => ['Maintenance', 'wrench', null, 'coming_soon', false, 'Planned and on-demand maintenance.'],
            'fleet'         => ['Fleet', 'truck', null, 'coming_soon', false, 'Vehicles, drivers and running costs.'],
        ]],
        'People & Payroll' => ['icon' => 'users', 'apps' => [
            'employees'   => ['Employees', 'users', null, 'coming_soon', true, 'Employee records and documents.'],
            'attendance'  => ['Attendance', 'clock', null, 'coming_soon', true, 'Check-ins, check-outs and timesheets.'],
            'leave'       => ['Leave', 'calendar-off', null, 'coming_soon', true, 'Leave requests and balances.'],
            'shifts'      => ['Shifts', 'calendar-clock', null, 'coming_soon', false, 'Rosters and shift planning.'],
            'payroll'     => ['Payroll', 'banknote', null, 'coming_soon', false, 'Salaries, payslips and payroll runs.'],
            'recruitment' => ['Recruitment', 'user-plus', null, 'coming_soon', false, 'Job openings and applicants.'],
            'performance' => ['Performance', 'gauge', null, 'coming_soon', false, 'Goals and reviews.'],
        ]],
        'Projects, Services & Support' => ['icon' => 'briefcase', 'apps' => [
            'projects'      => ['Projects', 'folder-kanban', null, 'coming_soon', true, 'Projects, milestones and budgets.'],
            'tasks'         => ['Tasks', 'list-checks', null, 'coming_soon', true, 'Task lists and assignments.'],
            'timesheets'    => ['Timesheets', 'timer', null, 'coming_soon', false, 'Time tracked against projects and tasks.'],
            'helpdesk'      => ['Helpdesk', 'life-buoy', null, 'coming_soon', true, 'Support tickets and replies.'],
            'field-service' => ['Field Service', 'map-pin', null, 'coming_soon', false, 'Jobs and technicians on site.'],
            'appointments'  => ['Appointments', 'calendar-check', null, 'coming_soon', true, 'Bookings and calendars.'],
        ]],
        'Documents & Workflow' => ['icon' => 'file-stack', 'apps' => [
            'document-management' => ['Document Management', 'folder-open', null, 'coming_soon', true, 'Files, folders and versions.'],
            'approvals'           => ['Approvals', 'check-check', null, 'coming_soon', false, 'Approval steps for documents and spending.'],
            'workflow-automation' => ['Workflow Automation', 'workflow', null, 'coming_soon', false, 'Rules that act when something happens.'],
            'e-signatures'        => ['Electronic Signatures', 'signature', null, 'coming_soon', false, 'Send documents to be signed.'],
            'ocr'                 => ['OCR', 'scan-text', null, 'coming_soon', false, 'Read bills and receipts from photos.'],
        ]],
        'Analytics, AI & Integrations' => ['icon' => 'sparkles', 'apps' => [
            'advanced-reports' => ['Advanced Reports', 'chart-line', null, 'coming_soon', true, 'Custom reports and dashboards.'],
            'analytics'        => ['Analytics', 'chart-pie', null, 'coming_soon', false, 'Trends and comparisons across all your apps.'],
            'ai-assistant'     => ['AI Assistant', 'bot', null, 'coming_soon', false, 'Ask questions about your business.'],
            'automation'       => ['Automation', 'zap', null, 'coming_soon', false, 'Scheduled and triggered automations.'],
            'integrations'     => ['Integrations', 'plug', null, 'coming_soon', false, 'Connect the tools you already use.'],
            'api-webhooks'     => ['API & Webhooks', 'webhook', null, 'coming_soon', false, 'Programmatic access and event hooks.'],
            'data-import'      => ['Data Import', 'file-up', null, 'coming_soon', false, 'Invoices, purchases and other records brought in from files. Contacts and items can be imported in Settings today.'],
            'migration'        => ['Migration', 'folder-input', null, 'coming_soon', false, 'Your records moved over from the system you use now.'],
            'external-sync'    => ['External Sync', 'refresh-cw', null, 'coming_soon', false, 'Records kept the same here and in your other systems.'],
        ]],
    ];

    /** A Lite edition's own line, where its family's names what only the Full one has. */
    private const LITE_DESCRIPTIONS = ['sales' => 'Quotations, proforma invoices and invoices, and the payments for them.'];

    /**
     * Families whose Full edition has nothing of its own yet - its page, Purchase
     * Orders or Recurring Expenses, says it is not built - so it is coming soon,
     * while their Lite is available. Take one out once its Full edition is built.
     */
    private const LITE_ONLY = ['purchases', 'expenses'];

    /**
     * Sort order is shared by the sidebar and the Apps Center. These three come
     * first, in the order Doc 01's sidebar lists them; the rest follow the
     * catalog.
     */
    private const FIRST = ['sales' => 10, 'purchases' => 20, 'expenses' => 30];

    /**
     * An app's own page (Doc 13 section 6): its full description and main
     * features, for the apps that are built - app_key => [description,
     * features]. An admin's own words are kept: see describe(). Changing one
     * here, add what it was to EARLIER_DETAILS.
     */
    private const DETAILS = [
        'sales' => [
            'Everything in Sales Lite, and what a growing sales team needs: sales orders delivered and invoiced in parts, price lists, deposits, returns, credit limits and sales teams. Turning it on keeps every record you made in Sales Lite.',
            [
                'Sales orders, delivered and invoiced at once or in parts',
                'Deliveries, with what is still to go out',
                'Price lists for chosen customers, items, quantities and dates',
                'Deposits and customer advances, taken off later invoices',
                'Returns, ending in a refund, a credit note, a replacement or a repair',
                'Quotations your customer accepts or rejects from its link',
                'Discount limits for your staff, and credit limits for your customers',
                'Salespeople and sales teams, with an Overview and reports of their own',
            ],
        ],
        'crm' => [
            'Follow every enquiry from the first call to the sale: leads with their source and owner, opportunities moving through your stages, and the calls, meetings and tasks around them - on the same contacts and sales documents as the rest of izSuite. Nothing in it counts as a sale until it is invoiced.',
            [
                'Leads with their source, score and owner, shared out by your own rules',
                'A lead turned into a contact and an opportunity, checked for duplicates first',
                'Opportunities on a board, in a list or on a calendar, through stages you name',
                'Calls, meetings and tasks, with reminders and what is overdue',
                'E-mails sent from a lead or an opportunity, on one timeline with everything else',
                'A forecast weighted by each stage\'s chance',
                'Quotations and orders made from an opportunity',
                'Won, lost and why, by salesperson and sales team',
            ],
        ],
        'pos' => [
            'Fast selling over the counter for shops and service desks: registers, cashier sessions, receipts, returns and cash counts, on the same customers, items, taxes and payment accounts as the rest of izSuite. A completed sale counts once, in Sales and the reports.',
            [
                'A quick selling screen with barcode search',
                'Sales held and resumed, discounts, and prices changed by those who may',
                'Your payment methods, several in one sale, each into its own account - or sold on credit',
                'Receipts printed, as PDFs or by e-mail, and a formal invoice when one is asked for',
                'Returns, refunds and exchanges from the receipt',
                'Registers with their own cashiers, receipt numbers and devices',
                'Cashier sessions with opening cash, counted closings, and X and Z reports',
                'A PIN for each cashier, and a manager\'s approval at the register',
            ],
        ],
        'ecommerce' => [
            'Your own online store, on the same customers, items, prices, taxes and payment accounts as the rest of izSuite: storefronts in your languages and currencies, orders that become your invoices, and returns that become your credit notes. An online order counts once, in Sales and the reports.',
            [
                'Storefronts with their own address, look, pages, languages, currencies and countries',
                'Your items published online, with their own words, pictures and options',
                'Checkout as a guest or with a customer account',
                'Delivery by your own zones and rates, pickup points and secure downloads',
                'Orders, payments and fulfilment kept apart, each with its status',
                'Discount codes, automatic discounts, and e-mails about a cart left behind',
                'Returns and refunds through your credit notes, and requests for a quotation',
                'Product reviews, which you moderate',
                'Online sales on the Dashboard and in the reports',
            ],
        ],
        'subscriptions' => [
            'Recurring plans for what you sell again and again - memberships, services, software, boxes - and the subscriptions your customers take, invoiced through your Sales invoices on schedule, on the same customers, items, taxes and payment accounts as the rest of izSuite. Each issued invoice counts once, in Sales and the reports.',
            [
                'Plans billed daily to yearly, in advance or in arrears: at a fixed price, per unit, in tiers or by usage',
                'Add-ons, free trials and one-time charges',
                'Invoices made on schedule by themselves, a customer\'s subscriptions together on one where you like',
                'Quantities, add-ons and plans changed mid-period, the difference worked out for you',
                'Pauses, renewals and cancellations, at once or at the end of the term',
                'Reminders for late payments, then suspension and cancellation when you say',
                'A secure page where customers see their subscriptions and invoices, and renew',
                'Plans sold in your online store, or started from a quotation or an order',
                'Recurring revenue, new and lost subscriptions, and trials in the reports',
            ],
        ],
        'marketing' => [
            'Write to your customers about what they agreed to hear: e-mail campaigns and journeys to the audiences you choose, sent in your name, on the same contacts and sales as the rest of izSuite - so you see what each campaign brought in.',
            [
                'E-mail campaigns sent at once, on a day you choose, or again and again',
                'Audiences you pick, or that fill themselves by your rules',
                'Journeys that write by themselves: after a first purchase, on a birthday, when a cart is left behind',
                'Templates of your own, and a test to yourself before anything goes out',
                'Consent for each purpose and channel, with where and when it was given, and a one-click way out',
                'Customer groups, for audiences, price lists and your online store',
                'Feedback asked for after a sale, with a rating and a comment',
                'Who opened, who clicked, and the sales that followed',
            ],
        ],
        'loyalty' => [
            'Bring your customers back: points for what they buy, tiers for the best of them, and coupons, gift cards and referrals - earned and used on your invoices, at the register and in your online store, in a programme with your own rules and your own name for its points.',
            [
                'Points for every amount spent, through the sales channels you choose',
                'More for an item, a category or a brand, a first purchase, joining or a birthday',
                'Points usable once a sale is paid and past its return period, expiring when you say',
                'Rewards for points: a discount, free delivery, a free item or a benefit of your own',
                'Tiers reached by spending, points or purchases, with more points and benefits of their own',
                'Coupons for a percentage, an amount, free delivery or a free item',
                'Gift cards, sold and taken as a payment',
                'Referrals, with a code for each customer and something for both sides',
            ],
        ],
        'sales_lite' => [
            'Everything a small business needs to quote, invoice and get paid: documents numbered your way, in your template and currency, shared as PDFs, by e-mail or by secure link.',
            [
                'Quotations, proforma invoices and invoices, with your numbering and template',
                'A quotation or proforma turned into an invoice in one step',
                'Customer payments, in part or in full, with receipts',
                'Credit notes, and refunds of their credit',
                'PDFs, e-mail and secure links for every document',
                'Sales reports, and sales on the Dashboard',
            ],
        ],
        'purchases_lite' => [
            'Record what the business buys as the bills arrive, pay suppliers in part or in full, and see what is still owed.',
            [
                'Purchases from suppliers, with their bills attached',
                'Supplier payments, in part or in full',
                'What is owed to each supplier, and when it is due',
                'Tax on purchases kept apart, where it can be claimed back',
                'Purchase reports, and purchases on the Dashboard',
            ],
        ],
        'expenses_lite' => [
            'Keep every business expense with its receipt and category, paid now or later, with the tax that can be claimed back kept apart.',
            [
                'Expenses by category and payee, with receipts attached',
                'Paid at once, or later in part or in full',
                'Tax that can be claimed back kept apart',
                'Expense reports, and expenses on the Dashboard',
            ],
        ],
    ];

    /**
     * What DETAILS said of an app before: app_key => the md5 of its
     * [description, features]. Words still as they were written then are
     * brought up to date; any an admin changed are not in it, and are kept.
     */
    private const EARLIER_DETAILS = [
        'pos'           => '78fda24f6a41dfbf2b55d2e794d9834d',
        'ecommerce'     => 'a8bebd6cef58a6e1aa8cb1ad8b9b8ba9',
        'subscriptions' => '4e6efc7508809b15d13b0f52aefa77c7',
        'marketing'     => '7d93f569db6a2b007ef617ae6a5f5b35',
        'loyalty'       => '48b7a035923b7cd16d32a0217ba08920',
    ];

    /** family => [required family => minimum edition] */
    private const DEPENDENCIES = [
        'inventory'     => ['purchases' => 'lite'],
        'pos'           => ['sales' => 'lite'],
        'ecommerce'     => ['sales' => 'lite'],
        'subscriptions' => ['sales' => 'lite'],
        'loyalty'       => ['sales' => 'lite'],
        'warehouses'    => ['inventory' => 'lite'],
        'barcode'       => ['inventory' => 'lite'],
        'manufacturing' => ['inventory' => 'lite'],
        'attendance'    => ['employees' => 'lite'],
        'leave'         => ['employees' => 'lite'],
        'shifts'        => ['employees' => 'lite'],
        'payroll'       => ['employees' => 'lite'],
        'timesheets'    => ['projects' => 'lite'],
    ];

    /** [section, family, label, icon, route, min edition, show if] in order */
    private const MENU = [
        ['core', null, 'Dashboard', 'layout-dashboard', '/dashboard', null, null],
        ['core', null, 'Contacts', 'users', '/contacts', null, null],
        ['core', null, 'Items', 'package', '/items', null, null],
        ['core', null, 'Payment Accounts', 'landmark', '/payment-accounts', null, 'has_payment_account'],
        ['core', null, 'Documents', 'files', '/documents', null, null],
        ['core', null, 'Reports', 'chart-column', '/reports', null, null],

        ['apps', 'sales', 'Invoices', 'receipt', '/sales/invoices', 'lite', null],
        ['apps', 'sales', 'Quotations', 'file-text', '/sales/quotations', 'lite', null],
        ['apps', 'sales', 'Proforma Invoices', 'file-check', '/sales/proformas', 'lite', null],
        ['apps', 'sales', 'Credit Notes', 'receipt-text', '/sales/credit-notes', 'lite', null],
        ['apps', 'sales', 'Payments Received', 'hand-coins', '/sales/payments', 'lite', null],
        ['apps', 'sales', 'Price Lists', 'tags', '/sales/price-lists', 'full', null],
        ['apps', 'sales', 'Sales Orders', 'clipboard-list', '/sales/orders', 'full', null],
        // Doc 16 Phase C: delivery notes.
        ['apps', 'sales', 'Deliveries', 'truck', '/sales/deliveries', 'full', null],
        ['apps', 'sales', 'Returns', 'undo-2', '/sales/returns', 'full', null],
        // Doc 16 Phase A: the Sales Overview, and the customers in the shared Contacts page.
        ['apps', 'sales', 'Overview', 'layout-dashboard', '/sales/overview', 'full', null],
        ['apps', 'sales', 'Customers', 'users', '/contacts?role=customer', 'full', null],
        ['apps', 'purchases', 'Purchases', 'file-minus', '/purchases', 'lite', null],
        ['apps', 'purchases', 'Payments Made', 'banknote', '/purchases/payments', 'lite', null],
        ['apps', 'purchases', 'Purchase Orders', 'clipboard-list', '/purchases/orders', 'full', null],
        ['apps', 'expenses', 'Expenses', 'wallet', '/expenses', 'lite', null],
        ['apps', 'expenses', 'Payments Made', 'banknote', '/expenses/payments', 'lite', null],
        ['apps', 'expenses', 'Recurring Expenses', 'repeat', '/expenses/recurring', 'full', null],
        // Doc 17 Phase A1: Leads while the business uses them, Opportunities, and the customers in the shared Contacts page.
        // Phase G1: the Overview first.
        ['apps', 'crm', 'Overview', 'layout-dashboard', '/crm/overview', 'lite', null],
        ['apps', 'crm', 'Leads', 'target', '/crm/leads', 'lite', 'crm_uses_leads'],
        ['apps', 'crm', 'Opportunities', 'handshake', '/crm/opportunities', 'lite', null],
        // Phase E1: activities.
        ['apps', 'crm', 'Activities', 'calendar-check', '/crm/activities', 'lite', null],
        // Phase G2: the Forecast.
        ['apps', 'crm', 'Forecast', 'trending-up', '/crm/forecast', 'lite', null],
        ['apps', 'crm', 'Customers', 'users', '/contacts?role=customer', 'lite', null],
        // Point of Sale (Doc 18), in 18.3's order as each phase adds its own: Phase C1 the selling screen.
        // Phase G2: its Overview, first.
        ['apps', 'pos', 'Overview', 'layout-dashboard', '/pos/overview', 'lite', null],
        ['apps', 'pos', 'Open POS', 'shopping-cart', '/pos/sell', 'lite', null],
        ['apps', 'pos', 'Registers', 'monitor', '/pos/registers', 'lite', null],
        ['apps', 'pos', 'Sessions', 'clock', '/pos/sessions', 'lite', null],
        // Phase G1: the pages of records.
        ['apps', 'pos', 'Orders', 'receipt', '/pos/orders', 'lite', null],
        ['apps', 'pos', 'Returns and Refunds', 'undo-2', '/pos/returns', 'lite', null],
        ['apps', 'pos', 'Cash Movements', 'wallet', '/pos/cash-movements', 'lite', null],
        // eCommerce (Doc 19), in 19.3's order as each phase adds its own: Phase J1 its Overview, first; Phase A1 its storefronts.
        ['apps', 'ecommerce', 'Overview', 'layout-dashboard', '/ecommerce/overview', 'lite', null],
        ['apps', 'ecommerce', 'Storefronts', 'store', '/ecommerce/storefronts', 'lite', null],
        // Phase B1: the catalog.
        ['apps', 'ecommerce', 'Catalog', 'library', '/ecommerce/catalog', 'lite', null],
        // Phase F1: its orders.
        ['apps', 'ecommerce', 'Orders', 'receipt', '/ecommerce/orders', 'lite', null],
        // Phase I1a: its orders' returns.
        ['apps', 'ecommerce', 'Returns', 'undo-2', '/ecommerce/returns', 'lite', null],
        // Phase H3a: its abandoned carts, after its orders (19.3).
        ['apps', 'ecommerce', 'Abandoned Carts', 'shopping-cart', '/ecommerce/abandoned-carts', 'lite', null],
        // Phase H4a: the requests for a quotation.
        ['apps', 'ecommerce', 'Quote Requests', 'message-square-quote', '/ecommerce/quote-requests', 'lite', null],
        // Phase H4e: the messages from the storefronts' contact pages.
        ['apps', 'ecommerce', 'Messages', 'mail', '/ecommerce/messages', 'lite', null],
        // Phase H1: its discounts.
        ['apps', 'ecommerce', 'Discounts', 'tag', '/ecommerce/discounts', 'lite', null],
        // Phase I4a: its product reviews, last as 19.3 lists them.
        ['apps', 'ecommerce', 'Reviews', 'star', '/ecommerce/reviews', 'lite', null],
        // Customer Subscriptions (Doc 20), in 20.3's order as each phase adds its own: Phase I1 its Overview, first; Phase A1 its plans,
        // Phase B1 its subscriptions, Phase C1 their recurring invoices, Phase F1 their usage.
        ['apps', 'subscriptions', 'Overview', 'layout-dashboard', '/subscriptions/overview', 'lite', null],
        ['apps', 'subscriptions', 'Plans', 'layers', '/subscriptions/plans', 'lite', null],
        ['apps', 'subscriptions', 'Subscriptions', 'repeat', '/subscriptions', 'lite', null],
        ['apps', 'subscriptions', 'Recurring Invoices', 'receipt', '/subscriptions/invoices', 'lite', null],
        ['apps', 'subscriptions', 'Usage', 'gauge', '/subscriptions/usage', 'lite', null],
        // Marketing (Doc 21), in 21.3's order as each phase adds its own: Phase A1 its Overview; Phase B2a its Audiences; Phase B1 its customer groups.
        ['apps', 'marketing', 'Overview', 'layout-dashboard', '/marketing', 'lite', null],
        ['apps', 'marketing', 'Campaigns', 'send', '/marketing/campaigns', 'lite', null],
        ['apps', 'marketing', 'Audiences', 'target', '/marketing/audiences', 'lite', null],
        ['apps', 'marketing', 'Customer Groups', 'users-round', '/marketing/customer-groups', 'lite', null],
        ['apps', 'marketing', 'Templates', 'layout-template', '/marketing/templates', 'lite', null],
        ['apps', 'marketing', 'Journeys', 'route', '/marketing/journeys', 'lite', null],
        // Phase I1a: the feedback customers gave.
        ['apps', 'marketing', 'Feedback', 'message-square-heart', '/marketing/feedback', 'lite', null],
        // Loyalty (Doc 21): Phase I3a its Overview; Phase F1a its programmes.
        ['apps', 'loyalty', 'Overview', 'layout-dashboard', '/loyalty', 'lite', null],
        ['apps', 'loyalty', 'Programmes', 'award', '/loyalty/programmes', 'lite', null],
        ['apps', 'loyalty', 'Members', 'id-card', '/loyalty/members', 'lite', null],
        // Phase G1a: its coupons.
        ['apps', 'loyalty', 'Coupons', 'ticket', '/loyalty/coupons', 'lite', null],
        // Phase H1a: its gift cards.
        ['apps', 'loyalty', 'Gift Cards', 'gift', '/loyalty/gift-cards', 'lite', null],
        // Phase H3a: its referral programmes.
        ['apps', 'loyalty', 'Referrals', 'user-plus', '/loyalty/referrals', 'lite', null],
        ['apps', 'inventory', 'Stock', 'boxes', '/inventory/stock', 'lite', null],
        ['apps', 'inventory', 'Adjustments', 'sliders-horizontal', '/inventory/adjustments', 'lite', null],

        ['bottom', null, 'Workspaces', 'building-2', '/workspace', null, null],
        ['bottom', null, 'Users', 'users', '/staff', null, null],
        ['bottom', null, 'Apps Center', 'layout-grid', '/apps-center', null, null],
        ['bottom', null, 'Settings', 'settings', '/settings', null, null],
    ];

    /** The permission a menu item needs (Doc 12 section 12), by its route; one not here is shown to every member. */
    private const MENU_PERMISSIONS = [
        '/dashboard'          => 'dashboard.view',
        '/contacts'           => 'contacts.view',
        '/items'              => 'items.view',
        '/payment-accounts'   => 'payment_accounts.view',
        '/documents'          => 'documents.view',
        '/reports'            => 'reports.view',
        '/sales/invoices'     => 'sales.invoices.view',
        '/sales/quotations'   => 'sales.quotations.view',
        '/sales/proformas'    => 'sales.proformas.view',
        '/sales/orders'       => 'sales.orders.view',
        '/sales/deliveries'   => 'sales.deliveries.view',
        '/sales/returns'      => 'sales.returns.view',
        '/sales/credit-notes' => 'sales.credit_notes.view',
        '/sales/payments'     => 'sales.payments.view',
        '/sales/price-lists'  => 'sales.price_lists.view',
        '/sales/overview'     => 'sales.values.view',
        '/contacts?role=customer' => 'contacts.view',
        '/crm/overview'       => 'crm.opportunities.view',
        '/crm/leads'          => 'crm.leads.view',
        '/crm/opportunities'  => 'crm.opportunities.view',
        '/crm/activities'     => 'crm.activities.view',
        '/crm/forecast'       => 'crm.opportunities.view',
        '/pos/overview'       => 'pos.orders.view',
        '/pos/sell'           => 'pos.selling.open',
        '/pos/registers'      => 'pos.registers.view',
        '/pos/sessions'       => 'pos.sessions.view',
        '/pos/orders'         => 'pos.orders.view',
        '/pos/returns'        => 'pos.returns.view',
        '/pos/cash-movements' => 'pos.cash.view',
        '/ecommerce/overview'    => 'ecommerce.orders.view',
        '/ecommerce/storefronts' => 'ecommerce.store.view',
        '/ecommerce/catalog'     => 'ecommerce.catalog.view',
        '/ecommerce/orders'      => 'ecommerce.orders.view',
        '/ecommerce/returns'     => 'ecommerce.orders.view',
        '/ecommerce/abandoned-carts' => 'ecommerce.orders.view',
        '/ecommerce/quote-requests' => 'ecommerce.orders.view',
        '/ecommerce/messages'       => 'ecommerce.orders.view',
        '/ecommerce/discounts'   => 'ecommerce.discounts.manage',
        '/ecommerce/reviews'     => 'ecommerce.reviews.moderate',
        '/subscriptions/overview' => 'subscriptions.subscriptions.view',
        '/subscriptions/plans'   => 'subscriptions.subscriptions.view',
        '/subscriptions'         => 'subscriptions.subscriptions.view',
        '/subscriptions/invoices' => 'subscriptions.subscriptions.view',
        '/subscriptions/usage'    => 'subscriptions.subscriptions.view',
        '/marketing'              => 'marketing.marketing.view',
        '/marketing/campaigns'       => 'marketing.marketing.view',
        '/marketing/audiences'       => 'marketing.marketing.view',
        '/marketing/customer-groups' => 'marketing.marketing.view',
        '/marketing/templates'       => 'marketing.marketing.view',
        '/marketing/journeys'        => 'marketing.marketing.view',
        '/marketing/feedback'        => 'marketing.feedback.view',
        '/loyalty'                   => 'loyalty.loyalty.view',
        '/loyalty/programmes'        => 'loyalty.loyalty.view',
        '/loyalty/members'           => 'loyalty.loyalty.view',
        '/loyalty/coupons'           => 'loyalty.loyalty.view',
        '/loyalty/gift-cards'        => 'loyalty.loyalty.view',
        '/loyalty/referrals'         => 'loyalty.loyalty.view',
        '/purchases'          => 'purchases.purchases.view',
        '/purchases/payments' => 'purchases.payments.view',
        '/expenses'           => 'expenses.expenses.view',
        '/expenses/payments'  => 'expenses.payments.view',
        '/staff'              => 'settings.users',
        '/apps-center'        => 'settings.apps',
        '/settings'           => 'settings.view',
    ];

    public function run(): void
    {
        $packages = Package::orderBy('rank')->get()->keyBy('key');

        $categoryOrder = 0;
        $appOrder      = 100;

        foreach (self::CATALOG as $categoryName => $category) {
            $categoryModel = AppCategory::firstOrCreate(
                ['name' => $categoryName],
                ['icon' => $category['icon'], 'sort_order' => $categoryOrder += 10, 'is_active' => true],
            );

            foreach ($category['apps'] as $family => [$name, $icon, $liteName, $status, $inStandard, $description]) {
                $sortOrder = self::FIRST[$family] ?? ($appOrder += 10);

                $editions = $liteName ? [Edition::Lite->value => $liteName, Edition::Full->value => $name] : [Edition::Full->value => $name];

                foreach ($editions as $edition => $editionName) {
                    $app = Application::firstOrCreate(
                        ['app_key' => $family.($edition === Edition::Lite->value ? '_lite' : '')],
                        [
                            'name'        => $editionName,
                            'description' => $edition === Edition::Lite->value ? (self::LITE_DESCRIPTIONS[$family] ?? $description) : $description,
                            'category_id' => $categoryModel->id,
                            'icon'        => $icon,
                            'status'      => $edition === Edition::Full->value && in_array($family, self::LITE_ONLY, true) ? Application::COMING_SOON : $status,
                            'is_active'   => true,
                            'family_key'  => $family,
                            'edition'     => $edition,
                            'sort_order'  => $sortOrder,
                        ],
                    );

                    $this->describe($app, $description);

                    // Plan access only for an app made just now: an admin's
                    // later changes in Package Access are left alone.
                    if ($app->wasRecentlyCreated) {
                        $lowest = match (true) {
                            $edition === Edition::Lite->value => 'starter',
                            $inStandard                       => 'standard',
                            default                           => 'premium',
                        };

                        $app->packages()->syncWithoutDetaching(
                            $packages->filter(fn (Package $p) => $p->rank >= $packages[$lowest]->rank)->pluck('id')->all()
                        );
                    }
                }
            }
        }

        foreach (self::DEPENDENCIES as $family => $needs) {
            foreach (Application::where('family_key', $family)->get() as $app) {
                foreach ($needs as $requiredFamily => $minEdition) {
                    AppDependency::firstOrCreate(
                        ['app_id' => $app->id, 'requires_family' => $requiredFamily],
                        ['min_edition' => $minEdition],
                    );
                }
            }
        }

        $menuOrder = 0;

        foreach (self::MENU as [$section, $family, $label, $icon, $route, $minEdition, $showIf]) {
            MenuItem::firstOrCreate(
                ['section' => $section, 'family_key' => $family, 'route' => $route],
                [
                    'label'          => $label,
                    'icon'           => $icon,
                    'min_edition'    => $minEdition,
                    'show_if'        => $showIf,
                    'permission_key' => self::MENU_PERMISSIONS[$route] ?? null,
                    'sort_order'     => $menuOrder += 10,
                    'is_active'      => true,
                ],
            );
        }

        // Businesses made before the catalog existed get their Lite apps now.
        Workspace::with('package')->each(fn (Workspace $workspace) => app(ProvisionWorkspaceApps::class)->handle($workspace));
    }

    /**
     * $app's words, where nobody has written any yet or they are still those
     * written here before. $familys is its family's one line, which a Lite
     * edition had before it had its own.
     */
    private function describe(Application $app, string $familys): void
    {
        if ($app->edition === Edition::Lite && $app->description === $familys) {
            $app->description = self::LITE_DESCRIPTIONS[$app->family_key] ?? $familys;
        }

        $earlier = md5(json_encode([$app->long_description, $app->features])) === (self::EARLIER_DETAILS[$app->app_key] ?? null);

        if (($app->long_description === null || $earlier) && isset(self::DETAILS[$app->app_key])) {
            [$app->long_description, $app->features] = self::DETAILS[$app->app_key];
        }

        $app->save();
    }
}
