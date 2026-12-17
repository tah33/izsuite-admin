<?php

use App\Services\User\Apps\CatalogVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Doc 21 Phase E1: engagement journeys (section 21.19). A journey enters
 * contacts on its trigger and takes each through its steps in order - an
 * e-mail, a wait, a simple condition - until they finish it or leave. Each
 * e-mail step sends through a campaign of its own, kept off the Campaigns
 * list (`marketing_campaigns.journey_id`), so its e-mails are checked,
 * tracked, unsubscribed from and counted in the sending controls as a
 * campaign's are; each time a contact goes through the journey, its e-mail
 * is theirs again (`marketing_campaign_messages.journey_enrolment_id`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketing_journeys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->foreignId('location_id')->nullable()->constrained()->nullOnDelete();     // none: the whole business
            $table->string('trigger', 30);                                                    // new_contact, first_purchase, completed_purchase, birthday, no_purchase
            $table->unsignedSmallInteger('trigger_days')->nullable();                         // no_purchase: the days without one
            $table->boolean('allow_reentry')->default(false);                                 // a contact again, for another event, once out of it
            $table->string('exit_condition', 30)->nullable();                                 // purchase: they leave it once they buy
            $table->string('status', 20)->default('draft');                                   // draft, active, paused, completed, archived
            $table->timestamp('checked_until')->nullable();                                   // what happened until then was looked at: from its activation, or its resume
            $table->timestamp('ended_at')->nullable();                                        // completed
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['workspace_id', 'status']);
        });

        Schema::table('marketing_campaigns', function (Blueprint $table) {
            $table->foreignId('journey_id')->nullable()->after('workspace_id')->constrained('marketing_journeys')->cascadeOnDelete();
        });

        Schema::create('marketing_journey_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('journey_id')->constrained('marketing_journeys')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');                                          // 1, 2...
            $table->string('kind', 20);                                                        // email, wait, condition
            $table->foreignId('template_id')->nullable()->constrained('marketing_templates')->nullOnDelete();
            $table->foreignId('consent_purpose_id')->nullable()->constrained('crm_options')->nullOnDelete();
            $table->foreignId('campaign_id')->nullable()->constrained('marketing_campaigns')->nullOnDelete();   // an e-mail step's own, from its journey's first activation
            $table->unsignedSmallInteger('wait_amount')->nullable();
            $table->string('wait_unit', 10)->nullable();                                       // hours, days
            $table->string('condition', 30)->nullable();                                       // opened, clicked, purchased, in_group, has_tag
            $table->foreignId('customer_group_id')->nullable()->constrained()->nullOnDelete();  // in_group's
            $table->string('tag', 30)->nullable();                                             // has_tag's
            $table->timestamps();

            $table->unique(['journey_id', 'position']);
        });

        Schema::create('marketing_journey_enrolments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('journey_id')->constrained('marketing_journeys')->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained()->cascadeOnDelete();
            $table->string('event_key', 100);                                                  // what entered them: one event enters them once
            $table->unsignedSmallInteger('position')->default(1);                              // the step they are at
            $table->timestamp('next_run_at')->nullable();                                      // when it is taken
            $table->string('status', 20)->default('active');                                   // active, completed, exited
            $table->string('exit_reason', 30)->nullable();
            $table->timestamp('entered_at');
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            // Short names: MySQL's are 64 characters at most.
            $table->unique(['journey_id', 'contact_id', 'event_key'], 'journey_enrolments_event_unique');
            $table->index(['journey_id', 'status', 'next_run_at'], 'journey_enrolments_due_index');
            $table->index(['contact_id', 'status'], 'journey_enrolments_contact_index');
        });

        Schema::table('marketing_campaign_messages', function (Blueprint $table) {
            $table->unsignedBigInteger('journey_enrolment_id')->default(0)->after('address');  // 0: a campaign's
            // The new index first: MySQL keeps campaign_id's foreign key on it.
            $table->unique(['campaign_id', 'address', 'journey_enrolment_id'], 'campaign_messages_enrolment_unique');
            $table->dropUnique(['campaign_id', 'address']);
            $table->index('journey_enrolment_id', 'campaign_messages_enrolment_index');
        });

        // After Templates, in a menu that exists: a fresh install gets it from AppCatalogSeeder.
        $templates = DB::table('menu_items')->where('family_key', 'marketing')->where('route', '/marketing/templates')->value('sort_order');

        if ($templates !== null && ! DB::table('menu_items')->where('family_key', 'marketing')->where('route', '/marketing/journeys')->exists()) {
            if (DB::table('menu_items')->where('family_key', 'marketing')->where('sort_order', $templates + 1)->exists()) {
                DB::table('menu_items')->where('family_key', 'marketing')->where('sort_order', '>', $templates)->increment('sort_order');
            }

            DB::table('menu_items')->insert([
                'section' => 'apps', 'family_key' => 'marketing', 'label' => 'Journeys', 'icon' => 'route', 'route' => '/marketing/journeys', 'min_edition' => 'lite',
                'permission_key' => 'marketing.marketing.view', 'sort_order' => $templates + 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        CatalogVersion::bump();
    }

    public function down(): void
    {
        DB::table('menu_items')->where('family_key', 'marketing')->where('route', '/marketing/journeys')->delete();

        CatalogVersion::bump();

        // The journeys' campaigns go with them, their e-mails too: a campaign's e-mail is its address's once more.
        DB::table('marketing_campaigns')->whereNotNull('journey_id')->delete();

        Schema::table('marketing_campaign_messages', function (Blueprint $table) {
            $table->unique(['campaign_id', 'address']);
            $table->dropIndex('campaign_messages_enrolment_index');
            $table->dropUnique('campaign_messages_enrolment_unique');
            $table->dropColumn('journey_enrolment_id');
        });

        Schema::dropIfExists('marketing_journey_enrolments');
        Schema::dropIfExists('marketing_journey_steps');

        Schema::table('marketing_campaigns', function (Blueprint $table) {
            $table->dropConstrainedForeignId('journey_id');
        });

        Schema::dropIfExists('marketing_journeys');
    }
};
