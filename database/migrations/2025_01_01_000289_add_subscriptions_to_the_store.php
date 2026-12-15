<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 20 Phase I4a: subscriptions bought at the storefront (section 20.34).
 *
 * - A catalog product sold By Subscription names the plan it sells
 *   (catalog_products.customer_plan_id); a plan deleted leaves it without
 *   one, so the store shows it Unavailable.
 * - An online order's line keeps the plan and version it bought
 *   (ecommerce_order_lines.customer_plan_id, plan_version) - none for a
 *   product or its shipping.
 * - The subscription made as the order is confirmed keeps its order
 *   (customer_subscriptions.ecommerce_order_id); an order deleted leaves the
 *   subscription as it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalog_products', function (Blueprint $table) {
            $table->foreignId('customer_plan_id')->nullable()->after('sales_method')->constrained('customer_plans')->nullOnDelete();
        });

        Schema::table('ecommerce_order_lines', function (Blueprint $table) {
            $table->foreignId('customer_plan_id')->nullable()->after('item_id')->constrained('customer_plans')->nullOnDelete();
            $table->unsignedInteger('plan_version')->nullable()->after('customer_plan_id');
        });

        Schema::table('customer_subscriptions', function (Blueprint $table) {
            $table->foreignId('ecommerce_order_id')->nullable()->after('opportunity_id')->constrained('ecommerce_orders')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('customer_subscriptions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ecommerce_order_id');
        });

        Schema::table('ecommerce_order_lines', function (Blueprint $table) {
            $table->dropColumn('plan_version');
            $table->dropConstrainedForeignId('customer_plan_id');
        });

        Schema::table('catalog_products', function (Blueprint $table) {
            $table->dropConstrainedForeignId('customer_plan_id');
        });
    }
};
