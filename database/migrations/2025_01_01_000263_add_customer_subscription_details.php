<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 20 Phase B2: a subscription's other fields (section 20.9) - its
 * salesperson and sales team, its own billing address (none: its customer's),
 * and its discount: a percentage of, or an amount off, each period's
 * recurring charges that take one. Its amount becomes each period's charges
 * less the discount (the discount_amount), before tax. Its attachments are
 * kept as any record's files are.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_subscriptions', function (Blueprint $table) {
            $table->foreignId('salesperson_id')->nullable()->after('location_id')->constrained('users')->nullOnDelete();
            $table->foreignId('sales_team_id')->nullable()->after('salesperson_id')->constrained('sales_teams')->nullOnDelete();
            $table->json('billing_address')->nullable()->after('sales_team_id');            // {line1, line2, city, state, postal_code, country}; null: the customer's
            $table->string('discount_type', 10)->nullable()->after('notes');               // percent | amount
            $table->decimal('discount_value', 15, 2)->nullable()->after('discount_type');  // a percentage, or an amount each period
            $table->decimal('discount_amount', 15, 2)->default(0)->after('discount_value'); // what it takes off each period
        });
    }

    public function down(): void
    {
        Schema::table('customer_subscriptions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('salesperson_id');
            $table->dropConstrainedForeignId('sales_team_id');
            $table->dropColumn(['billing_address', 'discount_type', 'discount_value', 'discount_amount']);
        });
    }
};
