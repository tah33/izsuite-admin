<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Doc 20 Phase E3a: an active subscription moved to another plan (section
 * 20.18's upgrades and downgrades) - today, on a day chosen, or at its next
 * renewal.
 *
 * - customer_subscription_changes: a plan change is a change of its own kind
 *   (kind plan; Phase D2b's are kind quantity), numbered with them, one at a
 *   time waiting: the plan and version it left and took, whether it bills
 *   more or less each period (direction, from_amount and to_amount, after its
 *   discount), the customer's confirmation and how it was given, and why its
 *   credit or charges could not be made as it took effect on its day
 *   (billing_note). Its lines say what it let go and took, its adjustments
 *   what it credited and charged, as a change's do. effective takes date too:
 *   on a day chosen.
 * - customer_subscription_settings.plan_change_confirmation: whether a plan
 *   change needs the customer's confirmation (20.18: "where required") - off
 *   to start.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_subscription_changes', function (Blueprint $table) {
            $table->string('kind', 10)->default('quantity')->after('number');                         // quantity | plan
            $table->foreignId('from_plan_id')->nullable()->after('proration')->constrained('customer_plans'); // an active plan is never deleted
            $table->unsignedInteger('from_plan_version')->nullable()->after('from_plan_id');
            $table->foreignId('to_plan_id')->nullable()->after('from_plan_version')->constrained('customer_plans');
            $table->unsignedInteger('to_plan_version')->nullable()->after('to_plan_id');
            $table->string('direction', 10)->nullable()->after('to_plan_version');                    // upgrade | downgrade | same
            $table->decimal('from_amount', 15, 2)->nullable()->after('direction');                    // each period before it, after its discount
            $table->decimal('to_amount', 15, 2)->nullable()->after('from_amount');                    // each period after it
            $table->boolean('confirmed')->default(false)->after('note');                              // the customer confirmed it
            $table->string('confirmation', 255)->nullable()->after('confirmed');                      // how: "By e-mail on 4 Dec"
            $table->string('billing_note', 500)->nullable()->after('confirmation');                   // why its credit or charges were not made as it took effect
        });

        Schema::table('customer_subscription_settings', function (Blueprint $table) {
            $table->boolean('plan_change_confirmation')->default(false)->after('default_proration');
        });
    }

    public function down(): void
    {
        Schema::table('customer_subscription_settings', function (Blueprint $table) {
            $table->dropColumn('plan_change_confirmation');
        });

        // Its plan changes go - a plan change's own invoice keeps its lines: only the row naming it goes, as D2b's down does.
        $billed = DB::table('customer_subscription_changes')->where('kind', 'plan')->whereNotNull('billed_period_id')->pluck('billed_period_id')->all();
        DB::table('customer_subscription_changes')->where('kind', 'plan')->delete();
        DB::table('customer_subscription_periods')->whereIn('id', $billed)->where('kind', 'change')->delete();

        Schema::table('customer_subscription_changes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('from_plan_id');
            $table->dropConstrainedForeignId('to_plan_id');
            $table->dropColumn(['kind', 'from_plan_version', 'to_plan_version', 'direction', 'from_amount', 'to_amount', 'confirmed', 'confirmation', 'billing_note']);
        });
    }
};
