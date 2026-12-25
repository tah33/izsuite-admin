<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 12 section 25: while a move to a lower plan - or to Billing Starter,
 * once cancelled - waits for the end of the paid period, the Business Owner
 * can choose who and what stays active then. Those who do not are kept here -
 * {"member_ids": [...], "location_ids": [...]} - and switched off as the plan
 * moves.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspace_subscriptions', function (Blueprint $table) {
            $table->json('off_at_move')->nullable()->after('scheduled_cycle');
        });
    }

    public function down(): void
    {
        Schema::table('workspace_subscriptions', fn (Blueprint $table) => $table->dropColumn('off_at_move'));
    }
};
