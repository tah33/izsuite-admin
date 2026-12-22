<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 18 sections 18.10 and 18.16: a sale with a payment waiting to be
 * confirmed is Payment Pending until it is - completed then, or cancelled:
 * when, by whom and why. A payment keeps the session it was taken in - one
 * taken later is in another - and the session whose drawer gave it back.
 *
 * Sales made before stay as they are: completed, a payment of theirs still
 * to confirm or not.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_orders', function (Blueprint $table) {
            $table->timestamp('cancelled_at')->nullable()->after('completed_at');
            $table->foreignId('cancelled_by')->nullable()->after('cancelled_at')->constrained('users')->nullOnDelete();
            $table->string('cancel_reason', 500)->nullable()->after('cancelled_by');
        });

        Schema::table('pos_order_payments', function (Blueprint $table) {
            $table->foreignId('pos_session_id')->nullable()->after('pos_order_id')->constrained('pos_sessions')->nullOnDelete();
            $table->foreignId('returned_session_id')->nullable()->after('decline_reason')->constrained('pos_sessions')->nullOnDelete();
        });

        // Each payment so far was taken in its sale's session.
        DB::table('pos_order_payments')->update([
            'pos_session_id' => DB::raw('(SELECT pos_session_id FROM pos_orders WHERE pos_orders.id = pos_order_payments.pos_order_id)'),
        ]);
    }

    public function down(): void
    {
        Schema::table('pos_order_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pos_session_id');
            $table->dropConstrainedForeignId('returned_session_id');
        });

        Schema::table('pos_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropColumn(['cancelled_at', 'cancel_reason']);
        });
    }
};
