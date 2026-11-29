<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 19 Phase I3 - a received return completed by a replacement or a repair
 * (section 19.33):
 *
 * - ecommerce_returns.completed_as: how it was completed - refund (Phase
 *   I2a), replacement or repair - each completed return so far by its refund;
 * - for a replacement or a repair, the day it was sent, its carrier, tracking
 *   number and link, and who recorded it and when.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ecommerce_returns', function (Blueprint $table) {
            $table->string('completed_as', 20)->nullable()->after('cancelled_by');
            $table->date('sent_on')->nullable()->after('completed_as');
            $table->string('carrier', 100)->nullable()->after('sent_on');
            $table->string('tracking_number', 100)->nullable()->after('carrier');
            $table->string('tracking_url', 500)->nullable()->after('tracking_number');
            $table->timestamp('sent_at')->nullable()->after('tracking_url');
            $table->foreignId('sent_by')->nullable()->after('sent_at')->constrained('users')->nullOnDelete();
        });

        DB::table('ecommerce_returns')->where('status', 'completed')->update(['completed_as' => 'refund']);
    }

    public function down(): void
    {
        Schema::table('ecommerce_returns', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sent_by');
            $table->dropColumn(['completed_as', 'sent_on', 'carrier', 'tracking_number', 'tracking_url', 'sent_at']);
        });
    }
};
