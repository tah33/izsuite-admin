<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 20 Phase C2: invoice consolidation (section 20.14) - Settings →
 * Customer Subscriptions' Combine Invoices, off to start: a customer's
 * subscriptions billed the same day, alike in what one invoice holds, on one
 * invoice, each line keeping its own billing period.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_subscription_settings', function (Blueprint $table) {
            $table->boolean('consolidate_invoices')->default(false)->after('missed_invoices');
        });
    }

    public function down(): void
    {
        Schema::table('customer_subscription_settings', function (Blueprint $table) {
            $table->dropColumn('consolidate_invoices');
        });
    }
};
