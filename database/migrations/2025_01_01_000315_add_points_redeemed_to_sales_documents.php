<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 21 Phase G3a: loyalty points redeemed on a sale (sections 21.24 and
 * 21.33 - "a sale keeping its ... loyalty redemption"). A draft invoice holds
 * the points its customer means to spend; issuing it spends them - a Redeemed
 * entry in the member's ledger, linked to the invoice - and voiding it, or a
 * credit note crediting it, gives them back. The invoice keeps the points and
 * what they took off, a part of its discount.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_documents', function (Blueprint $table) {
            // The loyalty points it spends, and what they took off: a part of discount_total.
            $table->unsignedInteger('points_redeemed')->default(0)->after('coupon_discount');
            $table->decimal('points_discount', 15, 2)->default(0)->after('points_redeemed');
        });
    }

    public function down(): void
    {
        Schema::table('sales_documents', function (Blueprint $table) {
            $table->dropColumn(['points_redeemed', 'points_discount']);
        });
    }
};
