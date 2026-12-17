<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 21 Phase C4a: the campaigns' sending controls (21.18).
 *
 * - Each plan's campaign e-mails a month, as izSuite's admins set it - empty
 *   for no limit - a term its versions keep.
 * - The business's own controls, in Settings → Marketing: a daily limit, a
 *   campaign limit, a frequency cap, quiet hours, the countries campaigns
 *   are not sent to, and how many more times a refused e-mail is tried.
 * - A message's tries and its next one.
 * - A campaign going out that waits - for the quiet hours' end, the next
 *   day, a retry - and until when.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['packages', 'package_versions'] as $plans) {
            Schema::table($plans, function (Blueprint $table) {
                $table->unsignedInteger('marketing_email_limit')->nullable()->after('storefront_page_limit');
            });
        }

        Schema::table('marketing_settings', function (Blueprint $table) {
            $table->unsignedInteger('daily_limit')->nullable()->after('campaign_approval');
            $table->unsignedInteger('campaign_limit')->nullable()->after('daily_limit');
            $table->unsignedSmallInteger('frequency_cap')->nullable()->after('campaign_limit');
            $table->unsignedSmallInteger('frequency_days')->nullable()->after('frequency_cap');
            // "HH:MM", in the business's time zone.
            $table->string('quiet_from', 5)->nullable()->after('frequency_days');
            $table->string('quiet_until', 5)->nullable()->after('quiet_from');
            $table->json('excluded_countries')->nullable()->after('quiet_until');
            $table->unsignedTinyInteger('retries')->default(2)->after('excluded_countries');
        });

        Schema::table('marketing_campaign_messages', function (Blueprint $table) {
            $table->unsignedTinyInteger('attempts')->default(0)->after('failure_reason');
            $table->timestamp('retry_at')->nullable()->after('attempts');
            // The day's and the month's e-mails, and an address's within the frequency cap.
            $table->index(['workspace_id', 'status', 'sent_at']);
            $table->index(['workspace_id', 'address', 'sent_at']);
        });

        Schema::table('marketing_campaigns', function (Blueprint $table) {
            $table->timestamp('waiting_until')->nullable()->after('failure_reason');
            $table->string('waiting_for', 20)->nullable()->after('waiting_until');
        });
    }

    public function down(): void
    {
        Schema::table('marketing_campaigns', function (Blueprint $table) {
            $table->dropColumn(['waiting_until', 'waiting_for']);
        });

        Schema::table('marketing_campaign_messages', function (Blueprint $table) {
            $table->dropIndex(['workspace_id', 'status', 'sent_at']);
            $table->dropIndex(['workspace_id', 'address', 'sent_at']);
            $table->dropColumn(['attempts', 'retry_at']);
        });

        Schema::table('marketing_settings', function (Blueprint $table) {
            $table->dropColumn(['daily_limit', 'campaign_limit', 'frequency_cap', 'frequency_days', 'quiet_from', 'quiet_until', 'excluded_countries', 'retries']);
        });

        foreach (['package_versions', 'packages'] as $plans) {
            Schema::table($plans, function (Blueprint $table) {
                $table->dropColumn('marketing_email_limit');
            });
        }
    }
};
