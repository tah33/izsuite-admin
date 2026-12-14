<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 20 Phase H2a: what a customer may answer from their portal (section
 * 20.28) - a new price that waits for their answer, accepted or declined
 * (portal_price_answers), and the renewal by hand of their next term,
 * confirmed (portal_renewals) - both on at first. Answers given are kept
 * with the price change and the renewal, as an answer recorded by hand is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_subscription_settings', function (Blueprint $table) {
            $table->boolean('portal_price_answers')->default(true)->after('cancel_after_days');
            $table->boolean('portal_renewals')->default(true)->after('portal_price_answers');
        });
    }

    public function down(): void
    {
        Schema::table('customer_subscription_settings', function (Blueprint $table) {
            $table->dropColumn(['portal_price_answers', 'portal_renewals']);
        });
    }
};
