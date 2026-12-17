<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Doc 21 Phase C3a: sending a campaign (21.13, 21.15) - each recipient's
 * message: its contact, address, language and template version, the subject
 * it went with, its status - Queued, Sent, Failed, Skipped or Cancelled -
 * when it was sent, the mail service's reference and why it failed or was
 * skipped. Each address gets one message a campaign. A campaign gains when
 * its sending started and finished, who sent it - none when it went at its
 * time - who paused it, and why it failed or was paused.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketing_campaign_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('campaign_id')->constrained('marketing_campaigns')->cascadeOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained()->nullOnDelete();
            $table->string('channel', 20)->default('email');
            $table->string('address');
            $table->string('language', 10)->nullable();
            $table->foreignId('template_version_id')->nullable()->constrained('marketing_template_versions')->nullOnDelete();
            $table->string('subject')->nullable();
            $table->string('status', 20)->default('queued');
            $table->timestamp('sent_at')->nullable();
            $table->string('provider_reference')->nullable();
            $table->string('failure_reason', 500)->nullable();
            $table->timestamps();
            $table->unique(['campaign_id', 'address']);
            $table->index(['campaign_id', 'status']);
        });

        Schema::table('marketing_campaigns', function (Blueprint $table) {
            $table->timestamp('started_at')->nullable()->after('cancelled_at');
            $table->timestamp('finished_at')->nullable()->after('started_at');
            $table->foreignId('sent_by')->nullable()->after('finished_at')->constrained('users')->nullOnDelete();
            $table->foreignId('paused_by')->nullable()->after('sent_by')->constrained('users')->nullOnDelete();
            $table->timestamp('paused_at')->nullable()->after('paused_by');
            $table->string('failure_reason', 500)->nullable()->after('paused_at');
        });
    }

    public function down(): void
    {
        Schema::table('marketing_campaigns', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sent_by');
            $table->dropConstrainedForeignId('paused_by');
            $table->dropColumn(['started_at', 'finished_at', 'paused_at', 'failure_reason']);
        });

        Schema::dropIfExists('marketing_campaign_messages');
    }
};
