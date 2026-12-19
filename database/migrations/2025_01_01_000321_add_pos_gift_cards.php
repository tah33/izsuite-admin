<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 21 Phase H2c: gift cards taken at the Point of Sale (section 21.27).
 * A sale keeps what gift cards paid of it - their entries are linked to its
 * invoice, as on Sales invoices (Phase H2a) - and a return what it gave back
 * to them, with each card it went to as it was then.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_orders', function (Blueprint $table) {
            $table->decimal('gift_card_amount', 15, 2)->default(0)->after('credit_applied');
        });

        Schema::table('pos_returns', function (Blueprint $table) {
            $table->decimal('gift_card_refunded', 15, 2)->default(0)->after('refunded');
            // Each card given back to: [{card_id, number, last4, amount}].
            $table->json('gift_cards')->nullable()->after('gift_card_refunded');
        });
    }

    public function down(): void
    {
        Schema::table('pos_returns', function (Blueprint $table) {
            $table->dropColumn(['gift_card_refunded', 'gift_cards']);
        });

        Schema::table('pos_orders', function (Blueprint $table) {
            $table->dropColumn('gift_card_amount');
        });
    }
};
