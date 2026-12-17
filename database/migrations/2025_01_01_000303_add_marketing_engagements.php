<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Doc 21 Phase D1: engagement tracking (21.16). Each campaign e-mail's own
 * token - kept as its hash, as the unsubscribe links' are - and the links it
 * carried, which its clicks go through; Settings' tracking of opens and
 * clicks, and the attribution period (21.17, used from Phase D2); the
 * engagements; and the campaign e-mail an unsubscribe link came in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_campaign_messages', function (Blueprint $table) {
            $table->string('token_hash', 64)->nullable()->unique()->after('provider_reference');
            $table->json('links')->nullable()->after('token_hash');
        });

        Schema::table('marketing_settings', function (Blueprint $table) {
            $table->boolean('track_opens')->default(true)->after('retries');
            $table->boolean('track_clicks')->default(true)->after('track_opens');
            $table->unsignedTinyInteger('attribution_days')->default(7)->after('track_clicks');
        });

        Schema::create('marketing_engagements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('campaign_id')->constrained('marketing_campaigns')->cascadeOnDelete();
            $table->foreignId('message_id')->constrained('marketing_campaign_messages')->cascadeOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 20);                 // open | click | unsubscribe
            $table->string('url', 2048)->nullable();    // a click's link
            $table->timestamp('occurred_at');
            $table->timestamps();

            $table->index(['campaign_id', 'type']);
            $table->index(['message_id', 'type']);
        });

        Schema::table('marketing_unsubscribe_links', function (Blueprint $table) {
            $table->foreignId('message_id')->nullable()->after('contact_id')->constrained('marketing_campaign_messages')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('marketing_unsubscribe_links', function (Blueprint $table) {
            $table->dropConstrainedForeignId('message_id');
        });

        Schema::dropIfExists('marketing_engagements');

        Schema::table('marketing_settings', function (Blueprint $table) {
            $table->dropColumn(['track_opens', 'track_clicks', 'attribution_days']);
        });

        Schema::table('marketing_campaign_messages', function (Blueprint $table) {
            $table->dropUnique(['token_hash']);
            $table->dropColumn(['token_hash', 'links']);
        });
    }
};
