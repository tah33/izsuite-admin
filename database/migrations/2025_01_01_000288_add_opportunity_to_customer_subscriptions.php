<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 20 Phase I3: the CRM opportunity a subscription was made from (section
 * 20.34) - a won one, or the one its quotation or sales order was made from;
 * none: made on its own. Its page links to it, and the opportunity's lists
 * the subscriptions made from it. An opportunity deleted leaves the
 * subscription as it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_subscriptions', function (Blueprint $table) {
            $table->foreignId('opportunity_id')->nullable()->after('source_document_id')->constrained('crm_opportunities')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('customer_subscriptions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('opportunity_id');
        });
    }
};
