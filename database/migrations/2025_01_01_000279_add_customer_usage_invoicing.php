<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 20 Phase F2: metered invoicing (20.23) - a billing period's approved
 * usage billed once the period has ended.
 *
 * - customer_subscription_periods: usage_from and usage_until, the days
 *   whose usage its invoice bills - the periods ended by its billing day
 *   not billed before - fixed as it is first invoiced, kept as it is
 *   invoiced again; usage_lines, its metered lines and add-ons as it was
 *   invoiced - what its own days' usage is billed by, though its lines
 *   change after. Kind usage: an ended subscription's last usage, on an
 *   invoice of its own ("SUB-00001/Usage").
 * - customer_usage_records.billed_period_id: the billing period whose
 *   invoice billed it - Invoiced while that invoice stands.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_subscription_periods', function (Blueprint $table) {
            $table->date('usage_from')->nullable()->after('bill_on');
            $table->date('usage_until')->nullable()->after('usage_from');
            $table->json('usage_lines')->nullable()->after('usage_until');                 // [{line_id, addon, metric_id, item_id, description, included, unit_price}]
        });

        Schema::table('customer_usage_records', function (Blueprint $table) {
            $table->foreignId('billed_period_id')->nullable()->after('status')
                ->constrained('customer_subscription_periods')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('customer_usage_records', function (Blueprint $table) {
            $table->dropConstrainedForeignId('billed_period_id');
        });

        DB::table('customer_subscription_periods')->where('kind', 'usage')->delete();

        Schema::table('customer_subscription_periods', function (Blueprint $table) {
            $table->dropColumn(['usage_from', 'usage_until', 'usage_lines']);
        });
    }
};
