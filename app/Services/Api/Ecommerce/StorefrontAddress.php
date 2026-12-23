<?php

namespace App\Services\Api\Ecommerce;

use App\Models\User\EcommerceOrder;
use App\Models\User\Storefront;
use App\Services\Shared\Features;
use App\Support\FeatureCatalog;
use Illuminate\Support\Str;

/**
 * Where a storefront is reached (Doc 19 section 19.5). Once izSuite's server
 * answers for the stores' own names (config ecommerce.own_addresses), a store
 * is at a name of its own: its primary domain, else its izSuite address -
 * "https://shop.example.com". Until then, and while izSuite holds the feature
 * back for the business, it is on izSuite's own site:
 * "https://izsuite.com/store/rahman-online".
 *
 * Every link to a store is made here - in its e-mails, its payment links, its
 * customers' referral links - so they all lead to the same address, and the
 * store's other names redirect to it.
 */
class StorefrontAddress
{
    public function __construct(
        protected Features $features,
    ) {}

    /**
     * The address of $storefront's page $path: "/orders/…", "?ref=…", or none
     * for its home - in an e-mail to a customer, read in $language where that
     * is not its default one (Doc 19 section 19.4).
     */
    public function to(Storefront $storefront, string $path = '', ?string $language = null): string
    {
        $own = $this->own($storefront);

        if ($language !== null && $language !== $storefront->default_language) {
            $path .= (str_contains($path, '?') ? '&' : '?')."lang={$language}";
        }

        if ($own === null) {
            return rtrim((string) config('app.frontend_url'), '/').'/store/'.$storefront->code.$path;
        }

        return $own.($path === '' || str_starts_with($path, '/') ? $path : "/{$path}");
    }

    /** $order's page in its customer's account - null for one ordered without an account. */
    public function accountOrder(EcommerceOrder $order): ?string
    {
        return $order->storefront_customer_id === null ? null : $this->to($order->storefront, "/account/orders/{$order->id}", $order->language);
    }

    /** $storefront's own address, "https://shop.example.com" - null while it is on izSuite's own site. */
    public function own(Storefront $storefront): ?string
    {
        if (! config('ecommerce.own_addresses') || ! $this->features->isOn(FeatureCatalog::STORE_DOMAINS, $storefront->workspace)) {
            return null;
        }

        // As izSuite's own site is reached: https on the server, http and a port of its own on a developer's machine.
        $site = parse_url((string) config('app.frontend_url'));

        return ($site['scheme'] ?? 'https').'://'.$this->hostOf($storefront).(isset($site['port']) ? ":{$site['port']}" : '');
    }

    /** The name $storefront is to be reached at: its primary domain, else its izSuite address. */
    public function hostOf(Storefront $storefront): string
    {
        return $storefront->primaryDomain?->host ?? self::underIzsuite($storefront);
    }

    /** $storefront's izSuite address, "rahman-online.store.izsuite.com". */
    public static function underIzsuite(Storefront $storefront): string
    {
        return $storefront->code.'.'.self::izsuiteDomain();
    }

    /** The domain every storefront has its izSuite address under. */
    public static function izsuiteDomain(): string
    {
        return Str::lower((string) config('ecommerce.storefront_domain'));
    }
}
