<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 20 Phase H1: the customer portal's link (section 20.28).
 *
 * - customer_portal_links: a customer's secure link to their own page with
 *   the business - their subscriptions, what each bills and when, and their
 *   invoices, to see and pay - without signing in. One works at a time for a
 *   customer, e-mailed to them from a subscription's page, until it is
 *   revoked; each opening counted. Kept: never deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_portal_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained('contacts')->cascadeOnDelete();                   // the customer
            $table->string('token', 64)->unique();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_sent_at')->nullable();                                              // e-mailed last
            $table->foreignId('last_sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('views')->default(0);
            $table->timestamp('last_viewed_at')->nullable();
            $table->timestamps();

            $table->index(['contact_id', 'revoked_at'], 'customer_portal_links_contact_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_portal_links');
    }
};
