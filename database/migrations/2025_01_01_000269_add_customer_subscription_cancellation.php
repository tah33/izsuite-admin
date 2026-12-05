<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Doc 20 Phase E1: an active subscription cancelled (section 20.22) - at
 * once, at the end of its billing period, or on a day chosen - and, until
 * then, Cancellation Scheduled (20.10's status: the status column takes it).
 *
 * - cancels_on: the first day it is not billed - today, its next renewal,
 *   or the day chosen; on it, it is Cancelled (ended_at, ended_by and
 *   end_reason, as a trial's cancellation keeps them).
 * - how it was asked for: when (now | period_end | date), why, by whom
 *   (customer | business), whether its unused days are credited, and who
 *   scheduled it when; the credit note of those days.
 * - sales_document_lines.customer_subscription_charge: what a recurring
 *   invoice's line bills - its period (period), days before its anchor
 *   (partial), a change's charge (change) or a one-time charge (once) - so a
 *   credit of a period's unused days credits that period's own lines. Lines
 *   made before it have none: they are told by their words.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_subscriptions', function (Blueprint $table) {
            $table->date('cancels_on')->nullable()->after('end_reason');                         // the first day it is not billed
            $table->string('cancel_when', 10)->nullable()->after('cancels_on');                  // now | period_end | date
            $table->string('cancel_reason', 500)->nullable()->after('cancel_when');
            $table->string('cancel_requested_by', 10)->nullable()->after('cancel_reason');       // customer | business
            $table->boolean('cancel_credit')->default(false)->after('cancel_requested_by');      // its unused days credited
            $table->foreignId('cancel_scheduled_by')->nullable()->after('cancel_credit')->constrained('users')->nullOnDelete();
            $table->timestamp('cancel_scheduled_at')->nullable()->after('cancel_scheduled_by');
            $table->foreignId('cancel_credit_note_id')->nullable()->after('cancel_scheduled_at')->constrained('sales_documents')->nullOnDelete();

            $table->index(['workspace_id', 'status', 'cancels_on'], 'customer_subscriptions_cancelling');
        });

        Schema::table('sales_document_lines', function (Blueprint $table) {
            $table->string('customer_subscription_charge', 10)->nullable()->after('customer_subscription_line_id'); // period | partial | change | once
        });
    }

    public function down(): void
    {
        Schema::table('sales_document_lines', function (Blueprint $table) {
            $table->dropColumn('customer_subscription_charge');
        });

        // Scheduled again as it was before: active, its cancellation forgotten. Those cancelled stay so.
        DB::table('customer_subscriptions')->where('status', 'cancellation_scheduled')->update(['status' => 'active']);

        Schema::table('customer_subscriptions', function (Blueprint $table) {
            $table->dropIndex('customer_subscriptions_cancelling');
            $table->dropConstrainedForeignId('cancel_credit_note_id');
            $table->dropConstrainedForeignId('cancel_scheduled_by');
            $table->dropColumn(['cancels_on', 'cancel_when', 'cancel_reason', 'cancel_requested_by', 'cancel_credit', 'cancel_scheduled_at']);
        });
    }
};
