<?php

use App\Services\User\Apps\CatalogVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Doc 20 Phase I1 - the Subscriptions Overview (sections 20.3 and 20.4):
 * Subscriptions' Overview menu item, first in its menu, under View
 * Subscriptions.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Into a menu that exists, before its first item: a fresh install gets it from AppCatalogSeeder.
        $first = DB::table('menu_items')->where('family_key', 'subscriptions')->min('sort_order');

        if ($first !== null && ! DB::table('menu_items')->where('family_key', 'subscriptions')->where('route', '/subscriptions/overview')->exists()) {
            DB::table('menu_items')->insert([
                'section' => 'apps', 'family_key' => 'subscriptions', 'label' => 'Overview', 'icon' => 'layout-dashboard', 'route' => '/subscriptions/overview', 'min_edition' => 'lite',
                'permission_key' => 'subscriptions.subscriptions.view', 'sort_order' => $first - 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        CatalogVersion::bump();
    }

    public function down(): void
    {
        DB::table('menu_items')->where('family_key', 'subscriptions')->where('route', '/subscriptions/overview')->delete();
        CatalogVersion::bump();
    }
};
