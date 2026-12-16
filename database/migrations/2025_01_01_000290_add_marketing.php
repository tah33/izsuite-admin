<?php

use App\Services\User\Apps\CatalogVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 21 Phase A1: Marketing comes on. The Apps Center offers Marketing - it
 * was coming soon - where an admin has not changed it since. Its menu gains
 * its Overview (section 21.3), the first of its sections.
 *
 * Settings → Marketing, Loyalty and Engagement (section 21.31) keeps, for
 * now, who its messages come from - the sender's name and the reply-to
 * address - and the language they are written in by default. The rest of
 * its settings come with the phases that use them.
 *
 * A consent answer (Doc 17's marketing_consents) also keeps the statement
 * the contact agreed to - or its version - and the country or region it was
 * given in (section 21.6). Its channel may now be push notifications too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketing_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('sender_name', 100)->nullable();                                 // null: the business's name
            $table->string('reply_to')->nullable();                                         // null: the business's e-mail
            $table->string('default_language', 10)->nullable();                            // null: the business's language
            $table->timestamps();
        });

        Schema::table('marketing_consents', function (Blueprint $table) {
            $table->string('statement', 500)->nullable()->after('source');                  // what was agreed to, or its version
            $table->string('region', 100)->nullable()->after('statement');                  // the country or region it was given in
        });

        $now = now();
        DB::table('apps')->where('app_key', 'marketing')->where('status', 'coming_soon')->update(['status' => 'available', 'updated_at' => $now]);

        // Into a menu that exists, after its last item: a fresh install gets it from AppCatalogSeeder.
        $last = DB::table('menu_items')->max('sort_order');

        if ($last !== null && ! DB::table('menu_items')->where('family_key', 'marketing')->where('route', '/marketing')->exists()) {
            DB::table('menu_items')->insert([
                'section' => 'apps', 'family_key' => 'marketing', 'label' => 'Overview', 'icon' => 'layout-dashboard', 'route' => '/marketing', 'min_edition' => 'lite',
                'permission_key' => 'marketing.marketing.view', 'sort_order' => $last + 10, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        CatalogVersion::bump();
    }

    public function down(): void
    {
        DB::table('menu_items')->where('family_key', 'marketing')->where('route', '/marketing')->delete();
        DB::table('apps')->where('app_key', 'marketing')->where('status', 'available')->update(['status' => 'coming_soon', 'updated_at' => now()]);
        CatalogVersion::bump();

        Schema::table('marketing_consents', function (Blueprint $table) {
            $table->dropColumn(['statement', 'region']);
        });

        Schema::dropIfExists('marketing_settings');
    }
};
