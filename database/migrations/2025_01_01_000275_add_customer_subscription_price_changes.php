<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Doc 20 Phase E4a: a plan's new prices applied to its subscriptions on an
 * earlier version (section 20.19's plan price changes) - at their next
 * renewal or from a day chosen, each customer told first, and asked to accept
 * it where the business wants that.
 *
 * - customer_subscription_periods.customer_plan_id and plan_version: the plan
 *   and version each billing period was billed on (20.19: "The applied Plan
 *   version is stored on every billing period"). Those kept so far take the
 *   plan their subscription was on as each began: the one its last plan
 *   change before then took, else the one its first plan change left, else
 *   the one it is on.
 * - customer_subscription_changes: a price change is a change of its own kind
 *   (kind price), moving its subscription to its plan's current version as a
 *   billing period begins. needs_answer: its customer is asked to accept it -
 *   their answer (accepted, declined), how they gave it, and who recorded it
 *   when. notice: how the customer was told of it (emailed, no_email - they
 *   have no address - or failed), and when. Its status may also be declined,
 *   or lapsed: not accepted by its day.
 * - customer_subscription_settings.price_change_notice_days: how many days
 *   ahead a price change is told at least - 30 to start.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_subscription_periods', function (Blueprint $table) {
            $table->foreignId('customer_plan_id')->nullable()->after('kind')->constrained('customer_plans'); // an active plan is never deleted
            $table->unsignedInteger('plan_version')->nullable()->after('customer_plan_id');
        });

        Schema::table('customer_subscription_changes', function (Blueprint $table) {
            $table->boolean('needs_answer')->default(false)->after('billing_note');                  // a price change its customer is asked to accept
            $table->string('answer', 10)->nullable()->after('needs_answer');                           // accepted | declined
            $table->string('answer_how', 255)->nullable()->after('answer');                            // "By e-mail on 4 Jan"
            $table->foreignId('answered_by')->nullable()->after('answer_how')->constrained('users')->nullOnDelete();
            $table->timestamp('answered_at')->nullable()->after('answered_by');
            $table->string('notice', 10)->nullable()->after('answered_at');                            // emailed | no_email | failed
            $table->timestamp('notice_at')->nullable()->after('notice');
        });

        Schema::table('customer_subscription_settings', function (Blueprint $table) {
            $table->unsignedSmallInteger('price_change_notice_days')->default(30)->after('plan_change_confirmation');
        });

        $this->fillPeriods();
    }

    public function down(): void
    {
        // Its price changes go: they billed nothing of their own - a subscription one moved keeps the version it took.
        DB::table('customer_subscription_changes')->where('kind', 'price')->delete();

        Schema::table('customer_subscription_settings', function (Blueprint $table) {
            $table->dropColumn('price_change_notice_days');
        });

        Schema::table('customer_subscription_changes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('answered_by');
            $table->dropColumn(['needs_answer', 'answer', 'answer_how', 'answered_at', 'notice', 'notice_at']);
        });

        Schema::table('customer_subscription_periods', function (Blueprint $table) {
            $table->dropConstrainedForeignId('customer_plan_id');
            $table->dropColumn('plan_version');
        });
    }

    /** Each period kept so far: the plan and version its subscription was on as it began. */
    private function fillPeriods(): void
    {
        $day   = fn ($value) => substr((string) $value, 0, 10);
        $moves = DB::table('customer_subscription_changes')
            ->where('kind', 'plan')
            ->where('status', 'applied')
            ->orderBy('customer_subscription_id')
            ->orderBy('effective_on')
            ->orderBy('number')
            ->get(['customer_subscription_id', 'effective_on', 'from_plan_id', 'from_plan_version', 'to_plan_id', 'to_plan_version'])
            ->groupBy('customer_subscription_id');

        DB::table('customer_subscriptions')->select(['id', 'customer_plan_id', 'plan_version'])->orderBy('id')->chunkById(200, function ($subscriptions) use ($moves, $day) {
            foreach ($subscriptions as $subscription) {
                $made = $moves->get($subscription->id);

                if ($made === null) {
                    DB::table('customer_subscription_periods')->where('customer_subscription_id', $subscription->id)
                        ->update(['customer_plan_id' => $subscription->customer_plan_id, 'plan_version' => $subscription->plan_version]);

                    continue;
                }

                foreach (DB::table('customer_subscription_periods')->where('customer_subscription_id', $subscription->id)->get(['id', 'starts_on']) as $period) {
                    $last = $made->filter(fn ($move) => $day($move->effective_on) <= $day($period->starts_on))->last();

                    DB::table('customer_subscription_periods')->where('id', $period->id)->update($last
                        ? ['customer_plan_id' => $last->to_plan_id, 'plan_version' => $last->to_plan_version]
                        : ['customer_plan_id' => $made->first()->from_plan_id, 'plan_version' => $made->first()->from_plan_version]);
                }
            }
        });
    }
};
