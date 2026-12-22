<?php

use App\Services\User\Apps\CatalogVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 21 Phase I3a: the Overview (21.4). Loyalty's menu starts with one of
 * its own - Marketing's shows Loyalty too, but a business may have Loyalty
 * without it - for whoever may view Loyalty. The points of a period are
 * added up across every member, by the day they moved.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loyalty_point_entries', fn (Blueprint $table) => $table->index(['workspace_id', 'occurred_on'], 'loyalty_point_entries_day_index'));

        // Into a menu that exists, before Programmes: a fresh install gets it from AppCatalogSeeder.
        $now   = now();
        $first = DB::table('menu_items')->where('family_key', 'loyalty')->where('route', '/loyalty/programmes')->value('sort_order');

        if ($first !== null && ! DB::table('menu_items')->where('family_key', 'loyalty')->where('route', '/loyalty')->exists()) {
            DB::table('menu_items')->where('family_key', 'loyalty')->where('sort_order', '>=', $first)->increment('sort_order');
            DB::table('menu_items')->insert([
                'section' => 'apps', 'family_key' => 'loyalty', 'label' => 'Overview', 'icon' => 'layout-dashboard', 'route' => '/loyalty', 'min_edition' => 'lite',
                'permission_key' => 'loyalty.loyalty.view', 'sort_order' => $first, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        CatalogVersion::bump();
    }

    public function down(): void
    {
        DB::table('menu_items')->where('family_key', 'loyalty')->where('route', '/loyalty')->delete();
        Schema::table('loyalty_point_entries', function (Blueprint $table) {
            // MySQL dropped the workspace's foreign key's own index for this one: it needs it back before this one goes.
            if (! Schema::hasIndex('loyalty_point_entries', 'loyalty_point_entries_workspace_id_foreign')) {
                $table->index('workspace_id', 'loyalty_point_entries_workspace_id_foreign');
            }

            $table->dropIndex('loyalty_point_entries_day_index');
        });
        CatalogVersion::bump();
    }
};
