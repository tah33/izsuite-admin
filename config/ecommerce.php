<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Storefront addresses (Doc 19 section 19.5)
    |--------------------------------------------------------------------------
    |
    | Every storefront has an address of its own under izSuite: its code under
    | this domain - rahman-online.store.izsuite.com. The server answers for
    | every name under it, with one wildcard certificate.
    |
    */

    'storefront_domain' => env('ECOMMERCE_STOREFRONT_DOMAIN', 'store.izsuite.com'),

    /*
    |--------------------------------------------------------------------------
    | Whether the stores are at their own addresses
    |--------------------------------------------------------------------------
    |
    | On once the server answers for every name under the domain above and for
    | the businesses' own domains, each with its certificate (see README.md,
    | "The stores' own addresses"). A store's links then lead to its primary
    | domain, else to its izSuite address, and its other addresses redirect
    | there. Off, every store is at FRONTEND_URL/store/{code}.
    |
    */

    'own_addresses' => (bool) env('ECOMMERCE_OWN_ADDRESSES', false),

    /*
    |--------------------------------------------------------------------------
    | A business's own domain
    |--------------------------------------------------------------------------
    |
    | Where a business points its own domain, with a CNAME record, so the
    | server answers for it - and issues its certificate - once the domain is
    | verified by its TXT record.
    |
    */

    'cname_target' => env('ECOMMERCE_CNAME_TARGET', 'domains.store.izsuite.com'),

];
