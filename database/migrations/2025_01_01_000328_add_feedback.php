<?php

use App\Services\User\Apps\CatalogVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 21 Phase I1a: customer feedback (21.29) - Settings' feedback templates,
 * each with its e-mail, the questions it asks, whether it may be answered
 * without a name, the consent purpose it keeps to and how long its links
 * work; the requests e-mailed to contacts about a sale, a delivery, an item,
 * a subscription or the business; and the answers, with their scores and
 * what was done about them. An anonymous answer names no contact, request or
 * sale. Marketing's menu gets Feedback, after its last item.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feedback_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('subject', 150);                             // its e-mail's
            $table->text('message');                                    // its e-mail's words, before the button
            $table->json('questions');                                  // of rating, csat, nps, comment, follow_up
            $table->boolean('allow_anonymous')->default(false);
            $table->foreignId('purpose_id')->nullable()->constrained('crm_options')->nullOnDelete();
            $table->boolean('agreed_only')->default(false);             // only those who agreed to its purpose are asked
            $table->unsignedSmallInteger('valid_days')->default(30);    // how long its links work
            $table->string('thanks', 500)->nullable();                  // what the page says once it is answered
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['workspace_id', 'is_active'], 'feedback_templates_active_index');
        });

        Schema::create('feedback_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('template_id')->constrained('feedback_templates')->cascadeOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->string('address');                                  // the e-mail address asked
            $table->string('about', 20);                                // sale | delivery | product | service | subscription | business
            $table->string('subject_type', 30)->nullable();             // invoice | online_order | delivery | shipment | item | subscription
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('subject_label', 200)->nullable();           // as it was called when asked
            $table->foreignId('location_id')->nullable()->constrained('locations')->nullOnDelete();
            $table->string('status', 20)->default('queued');            // queued | sent | answered | not_sent | cancelled
            $table->string('reason', 255)->nullable();                  // why it was not sent
            $table->char('token_hash', 64)->nullable();
            $table->unsignedSmallInteger('sends')->default(0);
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('answered_at')->nullable();               // none for an anonymous answer
            $table->timestamp('cancelled_at')->nullable();
            $table->string('source', 20)->default('api');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique('token_hash', 'feedback_requests_token_unique');
            $table->index(['workspace_id', 'status'], 'feedback_requests_status_index');
            $table->index(['workspace_id', 'sent_at'], 'feedback_requests_sent_index');
            $table->index(['contact_id', 'template_id'], 'feedback_requests_contact_index');
        });

        Schema::create('feedback_answers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('template_id')->constrained('feedback_templates')->cascadeOnDelete();
            $table->foreignId('request_id')->nullable()->constrained('feedback_requests')->nullOnDelete();   // none for an anonymous one
            $table->foreignId('contact_id')->nullable()->constrained('contacts')->nullOnDelete();             // likewise
            $table->boolean('is_anonymous')->default(false);
            $table->string('about', 20);
            $table->string('subject_type', 30)->nullable();             // an anonymous one's: only an item
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('subject_label', 200)->nullable();
            $table->foreignId('location_id')->nullable()->constrained('locations')->nullOnDelete();
            $table->unsignedTinyInteger('rating')->nullable();          // 1 to 5 stars
            $table->unsignedTinyInteger('csat')->nullable();            // 1 to 5, very unsatisfied to very satisfied
            $table->unsignedTinyInteger('nps')->nullable();             // 0 to 10
            $table->text('comment')->nullable();
            $table->boolean('may_contact')->nullable();                 // none: not asked, or not said
            $table->string('mood', 10)->nullable();                     // negative | neutral | positive; none: no score given
            $table->date('answered_on');                                // in the business's time zone
            $table->timestamp('followed_up_at')->nullable();
            $table->foreignId('followed_up_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('follow_up_note', 1000)->nullable();
            $table->timestamps();
            $table->unique('request_id', 'feedback_answers_request_unique');
            $table->index(['workspace_id', 'answered_on'], 'feedback_answers_day_index');
            $table->index(['workspace_id', 'mood'], 'feedback_answers_mood_index');
            $table->index(['subject_type', 'subject_id'], 'feedback_answers_subject_index');
        });

        // Into a menu that exists, after its last item: a fresh install gets it from AppCatalogSeeder.
        $now  = now();
        $last = DB::table('menu_items')->max('sort_order');

        if ($last !== null && ! DB::table('menu_items')->where('family_key', 'marketing')->where('route', '/marketing/feedback')->exists()) {
            DB::table('menu_items')->insert([
                'section' => 'apps', 'family_key' => 'marketing', 'label' => 'Feedback', 'icon' => 'message-square-heart', 'route' => '/marketing/feedback', 'min_edition' => 'lite',
                'permission_key' => 'marketing.feedback.view', 'sort_order' => $last + 10, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        CatalogVersion::bump();
    }

    public function down(): void
    {
        DB::table('menu_items')->where('family_key', 'marketing')->where('route', '/marketing/feedback')->delete();
        Schema::dropIfExists('feedback_answers');
        Schema::dropIfExists('feedback_requests');
        Schema::dropIfExists('feedback_templates');
        CatalogVersion::bump();
    }
};
