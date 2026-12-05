<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Doc 20 Phase D2b: an active subscription's quantities and add-ons changed
 * (section 20.17's "Changing quantity" and "Adding or removing an add-on").
 *
 * - customer_subscription_changes: each change, numbered per subscription -
 *   made today, or scheduled for its next renewal (cancelled until then) -
 *   what it changed, the days it prorated, its charges and credits, the
 *   period whose invoice billed its charges and the credit note of its
 *   credits.
 * - A change's charges invoiced at once are a row of their own among its
 *   billing periods (kind change, no number): "SUB-00001/Change 1". The kind
 *   column already takes it.
 * - sales_document_lines.customer_subscription_line_id: the subscription
 *   line a recurring invoice's line bills, so a credit finds what it credits.
 *   Lines made before it have none.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_subscription_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_subscription_id')->constrained('customer_subscriptions'); // an active subscription is never deleted
            $table->unsignedInteger('number');                                                       // from 1, per subscription
            $table->string('status', 20);                                                            // scheduled | applied | cancelled
            $table->string('effective', 10);                                                         // now | renewal
            $table->date('effective_on');                                                            // the business's day it takes effect
            $table->string('proration', 20);                                                         // its subscription's policy as it was made
            $table->json('lines');                                                                   // what it changed: each line's quantity from and to, an add-on taken or let go
            $table->date('period_starts_on')->nullable();                                            // the period it prorated - none: nothing prorated
            $table->date('period_ends_on')->nullable();
            $table->unsignedSmallInteger('days')->nullable();                                        // its days of that period, from its effective day
            $table->unsignedSmallInteger('of_days')->nullable();                                     // the period's days
            $table->json('adjustments')->nullable();                                                 // its charge and credit lines, before tax
            $table->decimal('charge_amount', 15, 2)->default(0);                                     // after its discount, before tax
            $table->decimal('credit_amount', 15, 2)->default(0);
            $table->foreignId('billed_period_id')->nullable()->constrained('customer_subscription_periods')->nullOnDelete(); // whose invoice billed its charges
            $table->foreignId('credit_note_id')->nullable()->constrained('sales_documents')->nullOnDelete();
            $table->string('note', 500)->nullable();                                                 // why
            $table->foreignId('made_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('applied_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['customer_subscription_id', 'number'], 'customer_subscription_changes_unique');
            $table->index(['workspace_id', 'status', 'effective_on'], 'customer_subscription_changes_due');
        });

        Schema::table('sales_document_lines', function (Blueprint $table) {
            $table->foreignId('customer_subscription_line_id')->nullable()->after('customer_subscription_period_id')
                ->constrained('customer_subscription_lines')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('sales_document_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('customer_subscription_line_id');
        });

        Schema::dropIfExists('customer_subscription_changes');

        // A change's own invoice keeps its lines: only the row naming it goes.
        DB::table('customer_subscription_periods')->where('kind', 'change')->delete();
    }
};
