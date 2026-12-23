<?php

namespace App\Http\Resources\Ecommerce;

use App\Services\Api\Ecommerce\StorefrontAddress;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A storefront's domains (Doc 19 Phase A3): its izSuite address, the host it
 * is to be reached at - its primary domain, else that address - where it is
 * reached now (on izSuite's own site until the stores are at their own
 * addresses), where the business's own domains point (a CNAME record), and
 * those domains.
 */
class StorefrontDomainsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $storefront = $this->resource['storefront'];
        $domains    = $this->resource['domains'];
        $address    = StorefrontAddress::underIzsuite($storefront);

        return [
            'address'      => $address,
            'primary_host' => $domains->firstWhere('is_primary', true)?->host ?? $address,
            'url'          => $this->resource['url'],
            'cname_target' => config('ecommerce.cname_target'),
            'domains'      => StorefrontDomainResource::collection($domains)->resolve($request),
        ];
    }
}
