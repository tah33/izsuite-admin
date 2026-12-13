<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Doc 20 Phase E4c: how a renewal treats the price (20.21) - a plan's, kept
 * in its versions, and a subscription's: its price kept (`keep`, as before)
 * or its plan's current prices taken as its term renews (`current`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_plans', function (Blueprint $table) {
            $table->string('renewal_price', 20)->default('keep')->after('renewal');
        });

        Schema::table('customer_subscriptions', function (Blueprint $table) {
            $table->string('renewal_price', 20)->default('keep')->after('renewal');
        });
    }

    /** The price changes made at a renewal stay as they were made: only the choice is forgotten. */
    public function down(): void
    {
        Schema::table('customer_subscriptions', function (Blueprint $table) {
            $table->dropColumn('renewal_price');
        });

        Schema::table('customer_plans', function (Blueprint $table) {
            $table->dropColumn('renewal_price');
        });
    }
};
