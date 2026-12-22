<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 21 Phase H3e: an invoice's referral code (21.28) - the one its new
 * customer was given by the friend who sent them, kept on the draft: its
 * referral is recorded as the invoice is issued.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_documents', function (Blueprint $table) {
            $table->string('referral_code', 20)->nullable()->after('points_discount');
        });
    }

    public function down(): void
    {
        Schema::table('sales_documents', function (Blueprint $table) {
            $table->dropColumn('referral_code');
        });
    }
};
