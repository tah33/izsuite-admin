<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 19 Phase I5 - the customer's notifications (sections 19.35 and 19.37's
 * notification templates): ecommerce_settings.customer_emails, the business's
 * own words added to each of an order's e-mails to its customer, and which of
 * the optional ones it does not send - by the e-mail's kind, holding only what
 * differs from sending each one as it is (null for none).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ecommerce_settings', function (Blueprint $table) {
            $table->json('customer_emails')->nullable()->after('review_held_words');
        });
    }

    public function down(): void
    {
        Schema::table('ecommerce_settings', function (Blueprint $table) {
            $table->dropColumn('customer_emails');
        });
    }
};
