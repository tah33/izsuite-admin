<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 19 Phase I4b - reports on product reviews (section 19.34):
 * ecommerce_review_reports, a customer's word that a published review should
 * not be there - why, and their comments - one each, open until the business
 * answers the review (keeping, rejecting or archiving it), which closes them.
 * A review is Reported while it has open reports: its status, a string, takes
 * the new value with no change of its own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ecommerce_review_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ecommerce_review_id')->constrained()->cascadeOnDelete();
            $table->foreignId('storefront_customer_id')->nullable()->constrained()->nullOnDelete();     // who reported it
            $table->string('reason', 20);                                                               // spam, offensive, off_topic, other
            $table->text('comments')->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->foreignId('answered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // Once each: Laravel's own name would pass MySQL's 64 characters.
            $table->unique(['ecommerce_review_id', 'storefront_customer_id'], 'ecommerce_review_reports_review_customer_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ecommerce_review_reports');
    }
};
