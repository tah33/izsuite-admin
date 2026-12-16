<?php

use App\Services\User\Apps\CatalogVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Doc 21 Phase B2a: audiences (21.8) - named lists of the business's
 * contacts that campaigns go to. Static ones for now, their contacts put in
 * by hand; Phase B2b brings dynamic ones, chosen by filters. Marketing's
 * menu gains Audiences between its Overview and Customer Groups (21.3).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audiences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('description', 500)->nullable();
            $table->string('type', 10)->default('static'); // static; dynamic with Phase B2b
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['workspace_id', 'name']);
        });

        Schema::create('audience_contacts', function (Blueprint $table) {
            $table->foreignId('audience_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained()->cascadeOnDelete();
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('added_at')->nullable();

            $table->primary(['audience_id', 'contact_id']);
            $table->index('contact_id');
        });

        // After the Overview, before Customer Groups, in a menu that exists: a fresh install gets it from AppCatalogSeeder.
        $overview = DB::table('menu_items')->where('family_key', 'marketing')->where('route', '/marketing')->value('sort_order');

        if ($overview !== null && ! DB::table('menu_items')->where('family_key', 'marketing')->where('route', '/marketing/audiences')->exists()) {
            DB::table('menu_items')->insert([
                'section' => 'apps', 'family_key' => 'marketing', 'label' => 'Audiences', 'icon' => 'target', 'route' => '/marketing/audiences', 'min_edition' => 'lite',
                'permission_key' => 'marketing.marketing.view', 'sort_order' => $overview + 2, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        CatalogVersion::bump();
    }

    public function down(): void
    {
        DB::table('menu_items')->where('family_key', 'marketing')->where('route', '/marketing/audiences')->delete();

        CatalogVersion::bump();

        Schema::dropIfExists('audience_contacts');
        Schema::dropIfExists('audiences');
    }
};
