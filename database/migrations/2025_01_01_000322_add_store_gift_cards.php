<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 21 Phase H2e: gift cards taken at the online store's checkout
 * (section 21.27). A card's value is taken as the order is placed - an entry
 * in its history linked to the order, then to its invoice once issued - and
 * the order keeps what its gift cards paid. A refund keeps what it gave back
 * to them, and to which, as a Point of Sale return does (Phase H2c).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loyalty_gift_card_entries', function (Blueprint $table) {
            $table->foreignId('ecommerce_order_id')->nullable()->after('sales_document_id')->constrained('ecommerce_orders')->nullOnDelete();
            $table->index(['ecommerce_order_id', 'id'], 'loyalty_gift_card_entries_order_index');
        });

        Schema::table('ecommerce_orders', function (Blueprint $table) {
            $table->decimal('gift_card_amount', 15, 2)->default(0)->after('points_discount');
        });

        Schema::table('ecommerce_refunds', function (Blueprint $table) {
            $table->decimal('gift_card_refunded', 15, 2)->default(0)->after('refunded');
            // Each card given back to: its id, number, last four and how much.
            $table->json('gift_cards')->nullable()->after('gift_card_refunded');
        });
    }

    public function down(): void
    {
        Schema::table('ecommerce_refunds', function (Blueprint $table) {
            $table->dropColumn(['gift_card_refunded', 'gift_cards']);
        });

        Schema::table('ecommerce_orders', function (Blueprint $table) {
            $table->dropColumn('gift_card_amount');
        });

        Schema::table('loyalty_gift_card_entries', function (Blueprint $table) {
            $table->dropForeign(['ecommerce_order_id']);
            $table->dropIndex('loyalty_gift_card_entries_order_index');
            $table->dropColumn('ecommerce_order_id');
        });
    }
};
