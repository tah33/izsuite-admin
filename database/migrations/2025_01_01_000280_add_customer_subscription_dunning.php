<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 20 Phase G2a: dunning's first part (20.27) - Past Due and reminders.
 *
 * - customer_subscription_settings.reminder_days: the days after an
 *   invoice's due day its customer is e-mailed a reminder while it is
 *   unpaid, "1,7,14" - none, empty.
 * - customer_subscriptions.dunning: past_due while an invoice of an active
 *   subscription is overdue - shown as its status, the subscription active
 *   underneath - and past_due_on, the first day it was; none once none is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_subscription_settings', function (Blueprint $table) {
            $table->string('reminder_days', 60)->default('1,7,14')->after('renewal_confirmation');
        });

        Schema::table('customer_subscriptions', function (Blueprint $table) {
            $table->string('dunning', 20)->nullable()->after('status');
            $table->date('past_due_on')->nullable()->after('dunning');
            $table->index(['workspace_id', 'dunning']);
        });
    }

    public function down(): void
    {
        Schema::table('customer_subscriptions', function (Blueprint $table) {
            $table->dropIndex(['workspace_id', 'dunning']);
            $table->dropColumn(['dunning', 'past_due_on']);
        });

        Schema::table('customer_subscription_settings', function (Blueprint $table) {
            $table->dropColumn('reminder_days');
        });
    }
};
