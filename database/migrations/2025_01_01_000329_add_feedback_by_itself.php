<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 21 Phase I2a: feedback asked for by itself (21.19, 21.29) - a
 * journey's step that asks with a feedback template, its requests kept to
 * the contact's time in it - and a template's own links, answered by
 * whoever opens them: the answer keeps the link, and the name and the way to
 * reach them that they chose to give.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_journey_steps', function (Blueprint $table) {
            $table->foreignId('feedback_template_id')->nullable()->after('points')->constrained('feedback_templates')->nullOnDelete();
        });

        Schema::table('feedback_requests', function (Blueprint $table) {
            $table->foreignId('journey_enrolment_id')->nullable()->after('source')->constrained('marketing_journey_enrolments')->nullOnDelete();
        });

        Schema::create('feedback_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('template_id')->constrained('feedback_templates')->cascadeOnDelete();
            $table->string('name', 100);                                // where it is put: "At the counter"
            $table->foreignId('location_id')->nullable()->constrained('locations')->nullOnDelete();
            $table->string('code', 24);                                 // in its address
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique('code', 'feedback_links_code_unique');
            $table->index(['workspace_id', 'template_id'], 'feedback_links_template_index');
        });

        Schema::table('feedback_answers', function (Blueprint $table) {
            $table->foreignId('link_id')->nullable()->after('request_id')->constrained('feedback_links')->nullOnDelete();
            $table->string('source', 10)->default('request')->after('link_id');     // request | link
            $table->string('given_name', 150)->nullable()->after('is_anonymous');    // through a link: who they say they are
            $table->string('given_contact', 255)->nullable()->after('given_name');   // and their e-mail or phone
        });
    }

    public function down(): void
    {
        Schema::table('feedback_answers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('link_id');
            $table->dropColumn(['source', 'given_name', 'given_contact']);
        });

        Schema::dropIfExists('feedback_links');

        Schema::table('feedback_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('journey_enrolment_id');
        });

        Schema::table('marketing_journey_steps', function (Blueprint $table) {
            $table->dropConstrainedForeignId('feedback_template_id');
        });
    }
};
