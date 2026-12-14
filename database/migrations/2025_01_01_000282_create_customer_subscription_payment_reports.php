<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 20 Phase G3a: payments reported through a subscription invoice's link
 * (section 20.25).
 *
 * - customer_subscription_payment_reports: a customer's word, on the page
 *   their invoice's secure link opens, that they paid it - how much, on what
 *   day, into which of the business's accounts the page shows (another way:
 *   none), their reference, name and note, and where from. Reported until the
 *   business records the payment, with it, or says it never reached them -
 *   not received, with why (a failed payment, 20.26). Kept: never deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_subscription_payment_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sales_document_id')->constrained('sales_documents');                 // the invoice: an issued one is never deleted
            $table->string('status', 20);                                                           // reported | recorded | not_received
            $table->foreignId('payment_account_id')->nullable()->constrained()->nullOnDelete();     // none: another way
            $table->string('account_name', 150)->nullable();                                        // as the page showed it
            $table->decimal('amount', 15, 2);
            $table->string('currency', 3);
            $table->date('paid_on');
            $table->string('reference', 100)->nullable();
            $table->string('name', 100)->nullable();
            $table->string('note', 1000)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->foreignId('sales_payment_id')->nullable()->constrained('sales_payments')->nullOnDelete();
            $table->foreignId('handled_by')->nullable()->constrained('users')->nullOnDelete();      // who recorded it, or marked it not received
            $table->timestamp('handled_at')->nullable();
            $table->string('reason', 500)->nullable();                                              // why it was not received
            $table->timestamps();

            $table->index(['sales_document_id', 'status'], 'customer_subscription_payment_reports_invoice_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_subscription_payment_reports');
    }
};
