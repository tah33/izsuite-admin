<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 21 Phase H2a: gift cards taken as a payment on Sales invoices
 * (section 21.27). A card's value taken for an invoice is an entry in its
 * history linked to the invoice; given back, another entry linked to the
 * one it gives back. The invoice keeps what gift cards paid of it - as it
 * keeps the credit applied to it - apart from the money it was paid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loyalty_gift_card_entries', function (Blueprint $table) {
            $table->foreignId('sales_document_id')->nullable()->after('reason')->constrained('sales_documents')->nullOnDelete();
            $table->foreignId('restores_entry_id')->nullable()->after('sales_document_id')->constrained('loyalty_gift_card_entries')->nullOnDelete();
            $table->index(['sales_document_id', 'id'], 'loyalty_gift_card_entries_document_index');
        });

        Schema::table('sales_documents', function (Blueprint $table) {
            $table->decimal('gift_card_amount', 15, 2)->default(0)->after('allocated_amount');
        });
    }

    public function down(): void
    {
        Schema::table('sales_documents', function (Blueprint $table) {
            $table->dropColumn('gift_card_amount');
        });

        Schema::table('loyalty_gift_card_entries', function (Blueprint $table) {
            $table->dropForeign(['restores_entry_id']);
            $table->dropForeign(['sales_document_id']);
            $table->dropIndex('loyalty_gift_card_entries_document_index');
            $table->dropColumn(['restores_entry_id', 'sales_document_id']);
        });
    }
};
