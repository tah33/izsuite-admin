<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 21 Phase H2g: gift cards sold (section 21.27). A card made for a whole
 * unit of an invoice's Gift Card line, once the invoice is paid, points at
 * the invoice and the line - and says when a credit note, or the invoice
 * voided, took it back. Null on every card there is: each was issued by hand.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loyalty_gift_cards', function (Blueprint $table) {
            $table->foreignId('sales_document_id')->nullable()->after('source')->constrained('sales_documents')->nullOnDelete();
            $table->foreignId('sales_document_line_id')->nullable()->after('sales_document_id')->constrained('sales_document_lines')->nullOnDelete();
            $table->timestamp('taken_back_at')->nullable()->after('sales_document_line_id');
            $table->index(['sales_document_id', 'taken_back_at'], 'loyalty_gift_cards_sale_index');
        });
    }

    public function down(): void
    {
        Schema::table('loyalty_gift_cards', function (Blueprint $table) {
            $table->dropForeign(['sales_document_line_id']);
            $table->dropForeign(['sales_document_id']);
            $table->dropIndex('loyalty_gift_cards_sale_index');
            $table->dropColumn(['sales_document_id', 'sales_document_line_id', 'taken_back_at']);
        });
    }
};
