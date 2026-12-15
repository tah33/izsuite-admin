<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 20 Phase I2b: the quotation or sales order a subscription was made
 * from (section 20.34) - none: made on its own. Its page links to it, and the
 * document's to the subscriptions made from it. A document deleted leaves the
 * subscription as it is, made from nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_subscriptions', function (Blueprint $table) {
            $table->foreignId('source_document_id')->nullable()->after('contact_id')->constrained('sales_documents')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('customer_subscriptions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('source_document_id');
        });
    }
};
