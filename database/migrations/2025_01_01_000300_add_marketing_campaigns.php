<?php

use App\Services\User\Apps\CatalogVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Doc 21 Phase C2a: campaigns (21.10 to 21.12) - an e-mail campaign's name,
 * scope, audience, consent purpose, template, objective, tags and notes; its
 * status, from Draft to Completed; when it is to go out; and who asked for
 * its approval, approved it, sent it back or cancelled it. Settings gain the
 * rule that campaigns wait for approval, off until turned on. Marketing's
 * menu gains Campaigns after the Overview (21.3).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketing_campaigns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('channel', 20)->default('email');       // email; SMS, messaging and push with their providers
            $table->foreignId('location_id')->nullable()->constrained()->nullOnDelete();   // none: the whole business
            $table->foreignId('audience_id')->nullable()->constrained('audiences')->nullOnDelete();
            $table->foreignId('consent_purpose_id')->nullable()->constrained('crm_options')->nullOnDelete();
            $table->foreignId('template_id')->nullable()->constrained('marketing_templates')->nullOnDelete();
            $table->string('objective', 20)->nullable();
            $table->json('tags')->nullable();
            $table->text('notes')->nullable();
            $table->string('send_method', 20)->nullable();         // now | schedule - none until it is scheduled or sent
            $table->timestamp('scheduled_for')->nullable();
            $table->string('status', 20)->default('draft');
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('requested_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('returned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('returned_at')->nullable();
            $table->string('return_reason', 500)->nullable();
            $table->foreignId('scheduled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['workspace_id', 'status']);
            $table->index(['status', 'scheduled_for']);
        });

        Schema::table('marketing_settings', function (Blueprint $table) {
            $table->boolean('campaign_approval')->default(false)->after('confirm_opt_in');
        });

        // After the Overview, in a menu that exists: a fresh install gets it from AppCatalogSeeder.
        $overview = DB::table('menu_items')->where('family_key', 'marketing')->where('route', '/marketing')->value('sort_order');

        if ($overview !== null && ! DB::table('menu_items')->where('family_key', 'marketing')->where('route', '/marketing/campaigns')->exists()) {
            if (DB::table('menu_items')->where('family_key', 'marketing')->where('sort_order', $overview + 1)->exists()) {
                DB::table('menu_items')->where('family_key', 'marketing')->where('sort_order', '>', $overview)->increment('sort_order');
            }

            DB::table('menu_items')->insert([
                'section' => 'apps', 'family_key' => 'marketing', 'label' => 'Campaigns', 'icon' => 'send', 'route' => '/marketing/campaigns', 'min_edition' => 'lite',
                'permission_key' => 'marketing.marketing.view', 'sort_order' => $overview + 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        CatalogVersion::bump();
    }

    public function down(): void
    {
        DB::table('menu_items')->where('family_key', 'marketing')->where('route', '/marketing/campaigns')->delete();

        CatalogVersion::bump();

        Schema::table('marketing_settings', function (Blueprint $table) {
            $table->dropColumn('campaign_approval');
        });

        Schema::dropIfExists('marketing_campaigns');
    }
};
