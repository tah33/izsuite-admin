<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Doc 20 Phase D2a: proration (section 20.17), for a subscription that
 * starts partway through a billing period.
 *
 * - A plan's proration policy, kept in each of its versions:
 *   - none: no proration;
 *   - immediate: charge or credit immediately;
 *   - next_invoice: add the adjustment to the next invoice;
 *   - next_renewal: apply the change at the next renewal.
 *   Plans kept before this phase take none, as they billed before it.
 * - A subscription's, as its plan version had it.
 * - Settings → Customer Subscriptions' proration policy for a new plan.
 * - The days from a subscription's start, or its trial's end, to its
 *   anchor, invoiced on their own under immediate: a row of their own among
 *   its billing periods (kind partial, no number). The kind column already
 *   takes it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_plans', function (Blueprint $table) {
            $table->string('proration', 20)->default('none')->after('trial_charges');          // none | immediate | next_invoice | next_renewal
        });

        Schema::table('customer_subscriptions', function (Blueprint $table) {
            $table->string('proration', 20)->default('none')->after('trial_charges');          // its plan version's
        });

        Schema::table('customer_subscription_settings', function (Blueprint $table) {
            $table->string('default_proration', 20)->default('next_invoice')->after('trial_notice_days'); // a new plan's
        });
    }

    public function down(): void
    {
        // A partial period's invoice lines keep their invoice: only the row naming the days goes.
        DB::table('customer_subscription_periods')->where('kind', 'partial')->delete();

        Schema::table('customer_subscription_settings', function (Blueprint $table) {
            $table->dropColumn('default_proration');
        });

        Schema::table('customer_subscriptions', function (Blueprint $table) {
            $table->dropColumn('proration');
        });

        Schema::table('customer_plans', function (Blueprint $table) {
            $table->dropColumn('proration');
        });
    }
};
