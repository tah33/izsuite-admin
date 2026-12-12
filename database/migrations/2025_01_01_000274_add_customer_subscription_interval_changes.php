<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Doc 20 Phase E3b: a subscription moved to a plan billed at another interval
 * or timing (section 20.18) - monthly to yearly, in advance to in arrears.
 *
 * - customer_subscription_changes: how a plan change found it billed and left
 *   it billed (from_ and to_ interval_count, interval_unit and timing) - each
 *   plan change made from now on keeps both; Phase E3a's, made before, none:
 *   billed alike. One billed otherwise begins its billing again from the day
 *   it takes effect: once a period of it has been invoiced, that re-anchoring
 *   is kept on it as it is made (anchor_on, and anchor_sequence: the period
 *   beginning that day), as Phase E2b keeps a pause's - its periods from then
 *   follow one another from that day at its new interval and timing.
 *
 * Rolled back, its re-anchorings are forgotten: roll it back only before a
 * subscription is moved to a plan billed otherwise, once it has been invoiced.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_subscription_changes', function (Blueprint $table) {
            $table->unsignedSmallInteger('from_interval_count')->nullable()->after('to_amount');
            $table->string('from_interval_unit', 10)->nullable()->after('from_interval_count'); // day | week | month | year
            $table->string('from_timing', 10)->nullable()->after('from_interval_unit');         // advance | arrears
            $table->unsignedSmallInteger('to_interval_count')->nullable()->after('from_timing');
            $table->string('to_interval_unit', 10)->nullable()->after('to_interval_count');
            $table->string('to_timing', 10)->nullable()->after('to_interval_unit');
            $table->date('anchor_on')->nullable()->after('to_timing');                           // its billing begun again that day
            $table->unsignedInteger('anchor_sequence')->nullable()->after('anchor_on');          // the period beginning on anchor_on, from 0
        });
    }

    public function down(): void
    {
        Schema::table('customer_subscription_changes', function (Blueprint $table) {
            $table->dropColumn(['from_interval_count', 'from_interval_unit', 'from_timing', 'to_interval_count', 'to_interval_unit', 'to_timing', 'anchor_on', 'anchor_sequence']);
        });
    }
};
