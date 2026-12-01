<?php

use App\Services\User\Apps\CatalogVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Doc 19 Phase J1 - the eCommerce Overview (sections 19.3 and 19.40):
 * eCommerce's Overview menu item, first in its menu as 19.3 lists it, under
 * View Orders.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Into a menu that exists, before its first item: a fresh install gets it from AppCatalogSeeder.
        $first = DB::table('menu_items')->where('family_key', 'ecommerce')->min('sort_order');

        if ($first !== null && ! DB::table('menu_items')->where('family_key', 'ecommerce')->where('route', '/ecommerce/overview')->exists()) {
            DB::table('menu_items')->insert([
                'section' => 'apps', 'family_key' => 'ecommerce', 'label' => 'Overview', 'icon' => 'layout-dashboard', 'route' => '/ecommerce/overview', 'min_edition' => 'lite',
                'permission_key' => 'ecommerce.orders.view', 'sort_order' => $first - 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        CatalogVersion::bump();
    }

    public function down(): void
    {
        DB::table('menu_items')->where('family_key', 'ecommerce')->where('route', '/ecommerce/overview')->delete();
        CatalogVersion::bump();
    }
};
