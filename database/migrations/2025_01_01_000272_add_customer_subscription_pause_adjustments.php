<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Doc 20 Phase E2c: a pause whose billing applies a prorated adjustment
 * (section 20.20's "Apply prorated adjustment" - customer_subscription_pauses.billing
 * takes prorate). Nothing is billed while it is paused, as when its billing is
 * stopped; its adjustment:
 *
 * - credit_note_id: the credit note of the billing period it was paused in,
 *   invoiced in advance, for its days from the pause - issued as it was
 *   paused. None: nothing was credited (billed in arrears, or nothing
 *   invoiced).
 * - charge_sequence, charge_from, charge_until, charge_days, charge_of_days:
 *   the rest of the billing period it resumed in - not billed, or credited as
 *   it was paused - charged for its days from the day it resumed: that
 *   period's number, its days charged, and its own days. None: nothing was
 *   charged (it resumed on a period's first day, or, billed in arrears, in
 *   the period it was paused in - billed as it ends for its days not paused).
 * - charge_period_id: the row whose invoice billed that charge - its own
 *   (kind resume, "SUB-00001/Resumed"), or its next period's. None while it
 *   waits for its next invoice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_subscription_pauses', function (Blueprint $table) {
            $table->foreignId('credit_note_id')->nullable()->after('anchor_sequence')->constrained('sales_documents')->nullOnDelete();
            $table->unsignedInteger('charge_sequence')->nullable()->after('credit_note_id');
            $table->date('charge_from')->nullable()->after('charge_sequence');
            $table->date('charge_until')->nullable()->after('charge_from');
            $table->unsignedSmallInteger('charge_days')->nullable()->after('charge_until');
            $table->unsignedSmallInteger('charge_of_days')->nullable()->after('charge_days');
            $table->foreignId('charge_period_id')->nullable()->after('charge_of_days')->constrained('customer_subscription_periods')->nullOnDelete();
        });
    }

    public function down(): void
    {
        // A pause that prorated reads as one whose billing stopped: its credit notes and invoices stay in Sales, as issued.
        DB::table('customer_subscription_pauses')->where('billing', 'prorate')->update(['billing' => 'stop']);

        Schema::table('customer_subscription_pauses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('charge_period_id');
            $table->dropConstrainedForeignId('credit_note_id');
            $table->dropColumn(['charge_sequence', 'charge_from', 'charge_until', 'charge_days', 'charge_of_days']);
        });
    }
};
