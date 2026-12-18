<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 21 Phase G2a: a coupon taken on a sale (section 21.26 - "Each
 * redemption links to its Sale"). A draft invoice holds its coupon in a row
 * not yet redeemed; issuing it redeems it, which is what counts as a use, and
 * voiding it releases it. The invoice keeps what its coupon took off, a part
 * of its discount, in coupon_discount.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loyalty_coupon_redemptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('coupon_id')->constrained('loyalty_coupons')->cascadeOnDelete();
            $table->string('code', 40);                                 // the code as it was taken
            $table->string('channel', 20);                              // sales | pos | store
            $table->foreignId('sales_document_id')->nullable()->unique()->constrained('sales_documents')->cascadeOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->decimal('amount', 15, 2);                           // what it took off, in the sale's currency
            $table->string('currency', 3);
            $table->decimal('base_amount', 15, 2)->nullable();          // in the base currency, once redeemed
            $table->timestamp('redeemed_at')->nullable();               // its sale made: a use from then on
            $table->timestamp('released_at')->nullable();               // its sale voided: a use no more
            $table->timestamps();

            $table->index(['coupon_id', 'redeemed_at', 'released_at'], 'loyalty_coupon_redemptions_uses_index');
            $table->index(['coupon_id', 'contact_id'], 'loyalty_coupon_redemptions_contact_index');
        });

        Schema::table('sales_documents', function (Blueprint $table) {
            // What its coupon took off: a part of discount_total.
            $table->decimal('coupon_discount', 15, 2)->default(0)->after('discount_total');
        });
    }

    public function down(): void
    {
        Schema::table('sales_documents', function (Blueprint $table) {
            $table->dropColumn('coupon_discount');
        });

        Schema::dropIfExists('loyalty_coupon_redemptions');
    }
};
