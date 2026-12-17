<?php

use App\Services\User\Apps\CatalogVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Doc 21 Phase C1a: e-mail templates (21.14) - what a campaign sends. A
 * template keeps its name, status and sender; each of its languages its
 * subject, message and the fallbacks for its variables, every change saved as
 * a new version of that language, the earlier ones kept, so what was sent
 * stays as it was. Marketing's menu gains Templates after Customer Groups
 * (21.3).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketing_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('channel', 20)->default('email');      // email; SMS, messaging and push with their providers
            $table->string('status', 20)->default('draft');       // draft | active | inactive
            $table->string('default_language', 10);
            $table->string('sender_name', 100)->nullable();        // empty: Marketing's sender name
            $table->string('reply_to')->nullable();                // empty: Marketing's reply-to address
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['workspace_id', 'name']);
        });

        Schema::create('marketing_template_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('template_id')->constrained('marketing_templates')->cascadeOnDelete();
            $table->string('language', 10);
            $table->unsignedInteger('version');
            $table->string('subject', 200);
            $table->mediumText('content');
            $table->json('fallbacks')->nullable();                 // {variable: the text used when a contact has no value}
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->unique(['template_id', 'language', 'version']);
        });

        // After Customer Groups, in a menu that exists: a fresh install gets it from AppCatalogSeeder.
        $groups = DB::table('menu_items')->where('family_key', 'marketing')->where('route', '/marketing/customer-groups')->value('sort_order');

        if ($groups !== null && ! DB::table('menu_items')->where('family_key', 'marketing')->where('route', '/marketing/templates')->exists()) {
            DB::table('menu_items')->insert([
                'section' => 'apps', 'family_key' => 'marketing', 'label' => 'Templates', 'icon' => 'layout-template', 'route' => '/marketing/templates', 'min_edition' => 'lite',
                'permission_key' => 'marketing.marketing.view', 'sort_order' => $groups + 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        CatalogVersion::bump();
    }

    public function down(): void
    {
        DB::table('menu_items')->where('family_key', 'marketing')->where('route', '/marketing/templates')->delete();

        CatalogVersion::bump();

        Schema::dropIfExists('marketing_template_versions');
        Schema::dropIfExists('marketing_templates');
    }
};
