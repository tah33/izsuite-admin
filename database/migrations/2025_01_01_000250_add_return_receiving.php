<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 19 Phase I1b - a return received or cancelled (section 19.33):
 *
 * - ecommerce_returns: the day it came, the business's note, and when and by
 *   whom it was recorded; or why it was cancelled, when, and by whom - no one
 *   when its customer withdrew it;
 * - ecommerce_return_lines.condition: each product as it came back -
 *   resellable, damaged, defective - or not_returned.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ecommerce_returns', function (Blueprint $table) {
            $table->date('received_on')->nullable()->after('decided_by');
            $table->text('received_note')->nullable()->after('received_on');
            $table->timestamp('received_at')->nullable()->after('received_note');
            $table->foreignId('received_by')->nullable()->after('received_at')->constrained('users')->nullOnDelete();
            $table->text('cancel_reason')->nullable()->after('received_by');
            $table->timestamp('cancelled_at')->nullable()->after('cancel_reason');
            $table->foreignId('cancelled_by')->nullable()->after('cancelled_at')->constrained('users')->nullOnDelete();
        });

        Schema::table('ecommerce_return_lines', function (Blueprint $table) {
            $table->string('condition', 20)->nullable()->after('quantity');
        });
    }

    public function down(): void
    {
        Schema::table('ecommerce_return_lines', function (Blueprint $table) {
            $table->dropColumn('condition');
        });

        Schema::table('ecommerce_returns', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropConstrainedForeignId('received_by');
            $table->dropColumn(['received_on', 'received_note', 'received_at', 'cancel_reason', 'cancelled_at']);
        });
    }
};
