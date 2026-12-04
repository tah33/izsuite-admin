<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Doc 20 Phase D1: trials and one-time charges (sections 20.15 and 20.16).
 *
 * - A plan's lines may be one-time too, not only its add-ons, each one-time
 *   line of a kind - a setup, activation or installation fee, an initial
 *   product charge, or another one-time charge (an add-on kept before, other)
 *   - their total its one-time amount, charged once, never in its amount.
 * - A plan's trial: its days, whether it is converted at its end when the
 *   customer agreed, and when its one-time charges are invoiced - with the
 *   first invoice after it, or as it starts, on an invoice of their own.
 * - A subscription's trial: the day it ends and billing starts, as its plan
 *   version had it; when it was started and by whom; its trial-ending
 *   notice; when the customer's agreement to be billed was confirmed (an
 *   active one's, as it was activated); and how it ended - Expired or
 *   Cancelled, when, by whom and why.
 * - A trial's one-time charges invoiced as it starts: a row of their own
 *   among its billing periods (kind setup, no number).
 * - Settings → Customer Subscriptions' trial-ending notice: so many days
 *   before a trial ends (0: none).
 * - Each subscription's history (customer_subscription_events): activated,
 *   trial started, converted, expired or cancelled - its activations so far
 *   kept as they were.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_plans', function (Blueprint $table) {
            $table->decimal('one_time_amount', 15, 2)->default(0)->after('amount');             // its one-time lines' total, charged once: add-ons aside
            $table->unsignedSmallInteger('trial_days')->default(0)->after('notes');              // 0: no trial
            $table->boolean('trial_auto_convert')->default(true)->after('trial_days');           // made active as its trial ends, when the customer agreed
            $table->string('trial_charges', 10)->default('after')->after('trial_auto_convert');  // after | start: when a trial's one-time charges are invoiced
        });

        foreach (['customer_plan_lines', 'customer_subscription_lines'] as $lines) {
            Schema::table($lines, function (Blueprint $table) {
                $table->string('charge_kind', 20)->nullable()->after('billing_model');           // one-time: setup | activation | installation | initial_product | other
            });

            DB::table($lines)->where('billing_model', 'one_time')->update(['charge_kind' => 'other']);
        }

        Schema::table('customer_subscriptions', function (Blueprint $table) {
            $table->date('trial_end_date')->nullable()->after('anchor_date');                    // the day its trial ends and billing starts; none: no trial
            $table->boolean('trial_auto_convert')->default(true)->after('trial_end_date');       // its plan version's
            $table->string('trial_charges', 10)->default('after')->after('trial_auto_convert');  // its plan version's
            $table->timestamp('agreed_at')->nullable()->after('agreement');                      // the customer's agreement to be billed confirmed
            $table->timestamp('trial_started_at')->nullable()->after('agreed_at');
            $table->foreignId('trial_started_by')->nullable()->after('trial_started_at')->constrained('users')->nullOnDelete();
            $table->string('trial_notice', 20)->nullable()->after('trial_started_by');           // emailed | no_email: its trial-ending notice
            $table->timestamp('trial_notice_at')->nullable()->after('trial_notice');
            $table->timestamp('ended_at')->nullable()->after('trial_notice_at');                 // Expired or Cancelled
            $table->foreignId('ended_by')->nullable()->after('ended_at')->constrained('users')->nullOnDelete(); // none: the schedule
            $table->string('end_reason', 255)->nullable()->after('ended_by');
        });

        DB::table('customer_subscriptions')->whereNotNull('activated_at')->update(['agreed_at' => DB::raw('activated_at')]);

        Schema::table('customer_subscription_periods', function (Blueprint $table) {
            $table->string('kind', 10)->default('period')->after('customer_subscription_id');    // period | setup: a trial's one-time charges as it starts
            $table->unsignedInteger('sequence')->nullable()->change();                           // none for a setup
        });

        Schema::table('customer_subscription_settings', function (Blueprint $table) {
            $table->unsignedTinyInteger('trial_notice_days')->default(3)->after('consolidate_invoices'); // 0: no trial-ending notice
        });

        Schema::create('customer_subscription_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_subscription_id')->constrained()->cascadeOnDelete();
            $table->string('event', 30);                                                         // activated | trial_started | converted | expired | cancelled
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30);
            $table->date('effective_on');                                                        // the business's day it took effect
            $table->string('note', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();             // none: the schedule
            $table->timestamps();

            $table->index(['customer_subscription_id', 'id']);
        });

        DB::table('customer_subscription_events')->insertUsing(
            ['workspace_id', 'customer_subscription_id', 'event', 'from_status', 'to_status', 'effective_on', 'user_id', 'created_at', 'updated_at'],
            DB::table('customer_subscriptions')->whereNotNull('activated_at')->orderBy('id')
                ->selectRaw("workspace_id, id, 'activated', 'draft', 'active', DATE(activated_at), activated_by, activated_at, activated_at"),
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_subscription_events');

        Schema::table('customer_subscription_settings', function (Blueprint $table) {
            $table->dropColumn('trial_notice_days');
        });

        DB::table('customer_subscription_periods')->where('kind', 'setup')->delete();

        Schema::table('customer_subscription_periods', function (Blueprint $table) {
            $table->unsignedInteger('sequence')->nullable(false)->change();
            $table->dropColumn('kind');
        });

        Schema::table('customer_subscriptions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('trial_started_by');
            $table->dropConstrainedForeignId('ended_by');
            $table->dropColumn(['trial_end_date', 'trial_auto_convert', 'trial_charges', 'agreed_at', 'trial_started_at', 'trial_notice', 'trial_notice_at', 'ended_at', 'end_reason']);
        });

        foreach (['customer_plan_lines', 'customer_subscription_lines'] as $lines) {
            Schema::table($lines, function (Blueprint $table) {
                $table->dropColumn('charge_kind');
            });
        }

        Schema::table('customer_plans', function (Blueprint $table) {
            $table->dropColumn(['one_time_amount', 'trial_days', 'trial_auto_convert', 'trial_charges']);
        });
    }
};
