<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 20 Phase H2b: whether a customer may cancel a subscription from their
 * portal (section 20.28) - as its billing period ends, or with a term that
 * renews, as its term ends - off at first: a business lets them. One they
 * cancelled is kept as any scheduled cancellation is.
 *
 * A subscription's end_reason widened to 500 characters: a cancellation's
 * reason - up to 500 - becomes it as it is cancelled, and did not fit.
 *
 * Who did it, where no member did: a cancellation scheduled by its customer
 * (cancel_from_portal), and each step of its history theirs (by_customer -
 * H2a's renewal confirmed there too) - not "someone no longer here", nor
 * the schedule.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_subscription_settings', function (Blueprint $table) {
            $table->boolean('portal_cancellations')->default(false)->after('portal_renewals');
        });

        Schema::table('customer_subscriptions', function (Blueprint $table) {
            $table->string('end_reason', 500)->nullable()->change();
        });

        Schema::table('customer_subscriptions', function (Blueprint $table) {
            $table->boolean('cancel_from_portal')->default(false)->after('cancel_scheduled_at');
        });

        Schema::table('customer_subscription_events', function (Blueprint $table) {
            $table->boolean('by_customer')->default(false)->after('user_id');
        });
    }

    public function down(): void
    {
        Schema::table('customer_subscription_events', function (Blueprint $table) {
            $table->dropColumn('by_customer');
        });

        Schema::table('customer_subscriptions', function (Blueprint $table) {
            $table->dropColumn('cancel_from_portal');
        });

        Schema::table('customer_subscriptions', function (Blueprint $table) {
            $table->string('end_reason', 255)->nullable()->change();
        });

        Schema::table('customer_subscription_settings', function (Blueprint $table) {
            $table->dropColumn('portal_cancellations');
        });
    }
};
