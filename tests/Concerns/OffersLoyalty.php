<?php

namespace Tests\Concerns;

use App\Models\Billing\Package;
use App\Models\Frontend\AppDependency;
use App\Models\Frontend\Application;

/**
 * For tests of Loyalty (Doc 21 Phase F): Sales Lite, then Loyalty - needing
 * it - in the catalog and on every plan, as AppCatalogSeeder sets them up.
 * A business made after offerLoyalty() starts with Sales Lite on; Loyalty
 * is turned on through the Apps Center.
 */
trait OffersLoyalty
{
    use OffersSalesLite;

    protected function offerLoyalty(): void
    {
        $this->offerSalesLite();

        $loyalty = Application::create([
            'app_key'     => 'loyalty',
            'name'        => 'Loyalty',
            'family_key'  => 'loyalty',
            'edition'     => 'full',
            'category_id' => Application::sole()->category_id,
            'sort_order'  => 70,
            'is_active'   => true,
            'status'      => 'available',
        ]);

        $loyalty->packages()->attach(Package::pluck('id'));
        AppDependency::create(['app_id' => $loyalty->id, 'requires_family' => 'sales', 'min_edition' => 'lite']);
    }
}
