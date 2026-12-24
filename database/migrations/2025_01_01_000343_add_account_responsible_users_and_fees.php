<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payment accounts' responsible users and fees (Doc 05):
 *
 * - payment_accounts.responsible_user_id: who looks after a cash account
 *   (section 7.1), if anyone was named.
 * - account_transfers.fee: what the transfer cost, in the From account's
 *   currency (section 13). Completing the transfer records it as an expense,
 *   which fee_expense_id then names.
 * - expenses.fee_for_type and fee_for_id: the transfer or payment the expense
 *   was the fee of (section 15; Expense::FEE_FOR has the kinds).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_accounts', function (Blueprint $table) {
            $table->foreignId('responsible_user_id')->nullable()->after('location_id')->constrained('users')->nullOnDelete();
        });

        Schema::table('account_transfers', function (Blueprint $table) {
            $table->decimal('fee', 15, 2)->nullable()->after('base_amount');
            $table->foreignId('fee_expense_id')->nullable()->after('fee')->constrained('expenses')->nullOnDelete();
        });

        Schema::table('expenses', function (Blueprint $table) {
            $table->string('fee_for_type', 30)->nullable()->after('reference');
            $table->unsignedBigInteger('fee_for_id')->nullable()->after('fee_for_type');
            $table->index(['fee_for_type', 'fee_for_id'], 'expenses_fee_for_index');
        });
    }

    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->dropIndex('expenses_fee_for_index');
            $table->dropColumn(['fee_for_type', 'fee_for_id']);
        });

        Schema::table('account_transfers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('fee_expense_id');
            $table->dropColumn('fee');
        });

        Schema::table('payment_accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('responsible_user_id');
        });
    }
};
