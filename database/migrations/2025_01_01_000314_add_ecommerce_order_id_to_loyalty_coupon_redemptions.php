<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 21 Phase G2e: a coupon taken at the online store's checkout (section
 * 21.26). Its use is counted as the order is placed - as the store's own
 * discount codes are - before the order has an invoice: the redemption keeps
 * its order, and the order's invoice once it is confirmed. Cancelling the
 * order releases it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loyalty_coupon_redemptions', function (Blueprint $table) {
            $table->foreignId('ecommerce_order_id')->nullable()->unique()->after('sales_document_id')->constrained('ecommerce_orders')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('loyalty_coupon_redemptions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ecommerce_order_id');
        });
    }
};
