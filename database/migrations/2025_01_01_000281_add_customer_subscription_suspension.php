<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 20 Phase G2b: dunning's rules - the days after an invoice's due day,
 * unpaid, a subscription Past Due is suspended, and cancelled - none: never,
 * as both are at first, a business's to choose. Rolled back, one suspended stays
 * paused - its pause to be resumed by hand - no longer marked suspended.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_subscription_settings', function (Blueprint $table) {
            $table->unsignedSmallInteger('suspend_after_days')->nullable()->after('reminder_days');
            $table->unsignedSmallInteger('cancel_after_days')->nullable()->after('suspend_after_days');
        });
    }

    public function down(): void
    {
        DB::table('customer_subscriptions')->where('dunning', 'suspended')->update(['dunning' => null, 'past_due_on' => null]);

        Schema::table('customer_subscription_settings', function (Blueprint $table) {
            $table->dropColumn(['suspend_after_days', 'cancel_after_days']);
        });
    }
};
