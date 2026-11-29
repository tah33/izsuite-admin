<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 19 Phase I2a - an online order's refunds (section 19.33):
 *
 * - ecommerce_refunds: each refund of an order - from one of its received
 *   returns, or from the order itself - its credit note of the order's
 *   invoice, the customer refund paid back out of the account the order's
 *   payment went into (none when nothing was paid back), what it credited,
 *   paid back and kept as the customer's credit, by which method, why, and
 *   who made it. Never deleted: its credit note and refund are Sales'.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ecommerce_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ecommerce_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ecommerce_return_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('credit_note_id')->constrained('sales_documents');
            $table->foreignId('sales_payment_id')->nullable()->constrained('sales_payments')->nullOnDelete();
            $table->foreignId('payment_account_id')->nullable()->constrained('payment_accounts')->nullOnDelete();
            $table->char('currency', 3);
            $table->decimal('total', 15, 2);
            $table->decimal('refunded', 15, 2)->default(0);
            $table->decimal('kept', 15, 2)->default(0);
            $table->string('method_name', 120)->nullable();
            $table->string('method_type', 30)->nullable();
            $table->text('reason');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['workspace_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ecommerce_refunds');
    }
};
