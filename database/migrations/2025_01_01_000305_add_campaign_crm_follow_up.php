<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Doc 21 Phase D3a: CRM's side of campaigns (21.32, and Doc 17's 17.6, 17.12,
 * 17.27 and 17.29). A lead's and an opportunity's campaign; what a campaign's
 * responses make in CRM - a lead or a follow-up activity - and for whom; and
 * what each recipient's response made, so it is made once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_leads', function (Blueprint $table) {
            $table->foreignId('marketing_campaign_id')->nullable()->after('source_details')->constrained('marketing_campaigns')->nullOnDelete();
        });

        Schema::table('crm_opportunities', function (Blueprint $table) {
            $table->foreignId('marketing_campaign_id')->nullable()->after('source_id')->constrained('marketing_campaigns')->nullOnDelete();
        });

        Schema::table('marketing_campaigns', function (Blueprint $table) {
            $table->string('crm_follow_up', 20)->nullable()->after('notes');                    // lead or activity: none, nothing made
            $table->foreignId('crm_follow_up_user_id')->nullable()->after('crm_follow_up')->constrained('users')->nullOnDelete();
        });

        Schema::table('marketing_campaign_messages', function (Blueprint $table) {
            $table->foreignId('crm_lead_id')->nullable()->constrained('crm_leads')->nullOnDelete();
            $table->foreignId('crm_activity_id')->nullable()->constrained('crm_activities')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('marketing_campaign_messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('crm_activity_id');
            $table->dropConstrainedForeignId('crm_lead_id');
        });

        Schema::table('marketing_campaigns', function (Blueprint $table) {
            $table->dropConstrainedForeignId('crm_follow_up_user_id');
            $table->dropColumn('crm_follow_up');
        });

        Schema::table('crm_opportunities', function (Blueprint $table) {
            $table->dropConstrainedForeignId('marketing_campaign_id');
        });

        Schema::table('crm_leads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('marketing_campaign_id');
        });
    }
};
