<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * The features izSuite can hold back (Doc 15 section 15.12): each asked about
 * where it goes out, bills or faces the public by itself
 * (Features::enabled()), at its routes in the API (EnsurePermission) and in
 * the sidebar (NavigationBuilder). A flag is made for one of these alone: for
 * any other, nothing would ask.
 *
 * A released one is on for every business until a flag says otherwise; one
 * not released yet is off until a flag opens it.
 *
 * - part: the app, or the part of izSuite, it belongs to.
 * - off: what stops while it is off. What was made with it is always kept.
 * - pages: its pages in the sidebar.
 * - routes: the API's routes that are its own, by how their names begin.
 */
final class FeatureCatalog
{
    public const CAMPAIGNS = 'marketing_campaigns';

    public const JOURNEYS = 'marketing_journeys';

    public const FEEDBACK = 'marketing_feedback';

    public const REFERRALS = 'loyalty_referrals';

    public const REVIEWS = 'product_reviews';

    public const CART_RECOVERY = 'cart_recovery';

    public const STORE_DOMAINS = 'store_domains';

    public const STORE_CURRENCIES = 'store_currencies';

    public const STORE_LANGUAGES = 'store_languages';

    public const RECURRING_INVOICES = 'recurring_invoices';

    public const CUSTOMER_PORTAL = 'customer_portal';

    public const IMPORTS = 'data_import';

    /** What a business is told at a page or an action of a feature that is off for it. */
    public const CLOSED = 'This part of izSuite is not available for your business right now. What you made with it is kept.';

    private const ALL = [
        self::CAMPAIGNS => [
            'name'   => 'Campaigns',
            'part'   => 'Marketing',
            'off'    => 'No campaign goes out: one on its way, or whose time comes, is paused until someone in the business resumes it.',
            'pages'  => ['/marketing/campaigns'],
            'routes' => ['api.marketing.campaigns.'],
        ],
        self::JOURNEYS => [
            'name'   => 'Journeys',
            'part'   => 'Marketing',
            'off'    => 'No journey runs: its contacts wait where they are, and go on from there once it is on again.',
            'pages'  => ['/marketing/journeys'],
            'routes' => ['api.marketing.journeys.'],
        ],
        self::FEEDBACK => [
            'name'   => 'Feedback',
            'part'   => 'Marketing',
            'off'    => 'No request for feedback goes out, and the feedback links do not open. A request already sent can still be answered.',
            'pages'  => ['/marketing/feedback'],
            'routes' => [
                'api.marketing.feedback.', 'api.marketing.feedback-requests.', 'api.marketing.contacts.feedback-options',
                'api.business-settings.marketing.feedback-templates.', 'api.business-settings.marketing.feedback-links.',
            ],
        ],
        self::REFERRALS => [
            'name'   => 'Referral programmes',
            'part'   => 'Loyalty',
            'off'    => 'No referral code is given, taken or rewarded, in the store, at the registers or on invoices. Those waiting are settled once it is on again.',
            'pages'  => ['/loyalty/referrals'],
            'routes' => ['api.loyalty.referral-programmes.', 'api.loyalty.referrers.', 'api.loyalty.referrals.'],
        ],
        self::REVIEWS => [
            'name'   => 'Product reviews',
            'part'   => 'eCommerce',
            'off'    => 'The online stores show and take no reviews.',
            'pages'  => ['/ecommerce/reviews'],
            'routes' => ['api.ecommerce.reviews.'],
        ],
        self::CART_RECOVERY => [
            'name'   => 'Cart recovery e-mails',
            'part'   => 'eCommerce',
            'off'    => 'No abandoned cart is e-mailed. The links already sent still open their carts.',
            'pages'  => [],
            'routes' => ['api.ecommerce.abandoned-carts.recovery'],
        ],
        self::STORE_DOMAINS => [
            'name'   => 'Stores\' own addresses',
            'part'   => 'eCommerce',
            'off'    => 'Stores open on izSuite\'s own site only, and no domain is added. The domains already there lead to it.',
            'pages'  => [],
            'routes' => ['api.ecommerce.domains.'],
        ],
        self::STORE_CURRENCIES => [
            'name'   => 'Stores in several currencies',
            'part'   => 'eCommerce',
            'off'    => 'Stores sell in their default currency alone, and a cart in another is priced in it again. The orders placed keep theirs.',
            'pages'  => [],
            'routes' => [],
        ],
        self::STORE_LANGUAGES => [
            'name'   => 'Stores in several languages',
            'part'   => 'eCommerce',
            'off'    => 'Stores are read in their default language alone, and their e-mails to customers are written in it.',
            'pages'  => [],
            'routes' => [],
        ],
        self::RECURRING_INVOICES => [
            'name'   => 'Recurring invoices',
            'part'   => 'Customer Subscriptions',
            'off'    => 'No subscription is invoiced, renewed or reminded on its day, nor by Invoice Now: what was missed is made up for once it is on again. A charge made as someone changes, resumes or starts one is still invoiced.',
            'pages'  => [],
            'routes' => [],
        ],
        self::CUSTOMER_PORTAL => [
            'name'   => 'Customer portal',
            'part'   => 'Customer Subscriptions',
            'off'    => 'No portal link is sent, and those already sent do not open.',
            'pages'  => [],
            'routes' => ['api.subscriptions.subscriptions.portal-link.'],
        ],
        self::IMPORTS => [
            'name'   => 'Imports from a file',
            'part'   => 'Contacts, Items, Usage, Marketing',
            'off'    => 'No file is imported, and an import on its way stops. The rows already added are kept.',
            'pages'  => [],
            'routes' => ['api.imports.'],
        ],
    ];

    /** Those listed that are not released yet: off until a flag opens them. */
    private const UNRELEASED = [];

    /** @return array<string, array{name: string, part: string, off: string, pages: list<string>, routes: list<string>}> by key */
    public static function all(): array
    {
        return self::ALL;
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::ALL);
    }

    public static function has(string $key): bool
    {
        return isset(self::ALL[$key]);
    }

    /** Whether feature $key is on for every business while no flag says otherwise. */
    public static function isReleased(string $key): bool
    {
        return self::has($key) && ! in_array($key, self::UNRELEASED, true);
    }

    /** The feature the API's route $name belongs to - null for one of none. */
    public static function ofRoute(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }

        foreach (self::ALL as $key => $feature) {
            if (Str::startsWith($name, $feature['routes'])) {
                return $key;
            }
        }

        return null;
    }

    /**
     * The sidebar's pages that are closed to a business with the features $on.
     *
     * @param  list<string>  $on
     * @return list<string>
     */
    public static function closedPages(array $on): array
    {
        return array_merge(...array_values(array_map(fn (array $feature) => $feature['pages'], array_diff_key(self::ALL, array_flip($on)))));
    }
}
