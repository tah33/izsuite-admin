<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 21 Phase G3e: loyalty points redeemed at the online store's checkout
 * (section 21.24). Spent as the order is placed - before the order has an
 * invoice - the order keeps them and what they take off, a part of its
 * discount, and their Redeemed entry keeps the order: linked to the order's
 * invoice as it is confirmed, given back as the order is cancelled.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ecommerce_orders', function (Blueprint $table) {
            $table->unsignedInteger('points_redeemed')->default(0)->after('discount_total');
            $table->decimal('points_discount', 15, 2)->default(0)->after('points_redeemed');
        });

        Schema::table('loyalty_point_entries', function (Blueprint $table) {
            $table->foreignId('ecommerce_order_id')->nullable()->after('sales_document_id')->constrained('ecommerce_orders')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('loyalty_point_entries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ecommerce_order_id');
        });

        Schema::table('ecommerce_orders', function (Blueprint $table) {
            $table->dropColumn(['points_redeemed', 'points_discount']);
        });
    }
};
