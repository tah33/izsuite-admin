<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 19 Phase I2b - a refund paid back by another of the store's payment
 * methods (section 19.33: "an authorised alternative method"):
 *
 * - ecommerce_refunds.method_reason: why it went back that way - none when
 *   it went back by the order's own method, or was kept as credit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ecommerce_refunds', function (Blueprint $table) {
            $table->text('method_reason')->nullable()->after('method_type');
        });
    }

    public function down(): void
    {
        Schema::table('ecommerce_refunds', function (Blueprint $table) {
            $table->dropColumn('method_reason');
        });
    }
};
