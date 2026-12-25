<?php

namespace App\Http\Resources\Billing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;

/**
 * One plan as the Pricing page and a business's Subscription compare them
 * (Doc 13 sections 2 and 11): what it costs - a price not yet announced, or
 * on a cycle it is not offered on, is null - the cycles it is offered on,
 * its trial, its limits - null for none - its reporting and support levels,
 * how many reports it has and the apps it includes. The Pricing page also
 * gets the countries a plan offered in some only is offered in (Doc 15 Phase
 * E3a), and those its trial is kept to; a business gets the trial it would
 * have.
 *
 * @property array $resource
 */
class PackageOfferResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $package = $this->resource;

        return [
            'key'              => $package['key'],
            'name'             => $package['name'],
            'description'      => $package['description'],
            'free'             => $package['free'],
            'price_currency'   => $package['price_currency'],
            'price_monthly'    => $package['price_monthly'],
            'price_yearly'     => $package['price_yearly'],
            'cycles'           => $package['cycles'],
            'trial_days'       => $package['trial_days'],
            'removes_branding' => $package['removes_branding'],
            'reporting_level'  => $package['reporting_level'],
            'reports'          => $package['reports'],
            'support_level'    => $package['support_level'],
            'storage_limit_mb' => $package['storage_limit_mb'],
            'business_limit'   => $package['business_limit'],
            'user_limit'       => $package['user_limit'],
            'location_limit'   => $package['location_limit'],
            'sells_online'     => $package['sells_online'],
            'storefront_limit' => $package['storefront_limit'],
            'storefront_page_limit' => $package['storefront_page_limit'],
            'markets'          => $package['markets'],
            'marketing_email_limit' => $package['marketing_email_limit'],
            'apps'             => $package['apps'],
            'coming_soon'      => $package['coming_soon'],
            // The countries it is offered in, and its trial given in: none named, every one - said on the public page only.
            ...Arr::only($package, ['offered_in', 'trial_in']),
            ...(array_key_exists('current', $package) ? ['current' => $package['current']] : []),
        ];
    }
}
