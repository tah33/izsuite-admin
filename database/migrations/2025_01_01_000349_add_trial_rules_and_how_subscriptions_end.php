<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Trials by country and by promotion code, and how a business left its last
 * plan (Doc 13 sections 12 and 19, Doc 15 section 15.13):
 *
 * - packages.trial_countries: the countries a plan's trial is given in - none
 *   named, wherever the plan is offered;
 * - promotions.trial_days: the free trial a code gives;
 * - workspace_subscriptions: the day it began (started_on), and the plan it
 *   last left, the day and how (left_package_id, left_on, left_as).
 *
 * The first day of a subscription now running is read from its records: its
 * trial's first day, where the trial led into it, else the first day its
 * first invoice paid for. How one now ended came to its end was not recorded,
 * so nothing is said of it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', fn (Blueprint $table) => $table->json('trial_countries')->nullable()->after('trial_days'));

        Schema::table('promotions', fn (Blueprint $table) => $table->unsignedSmallInteger('trial_days')->nullable()->after('currency'));

        Schema::table('workspace_subscriptions', function (Blueprint $table) {
            $table->date('started_on')->nullable()->after('status');
            $table->foreignId('left_package_id')->nullable()->constrained('packages')->nullOnDelete();
            $table->date('left_on')->nullable();
            $table->string('left_as', 20)->nullable();
        });

        foreach (DB::table('workspace_subscriptions')->whereIn('status', ['trialing', 'active', 'grace'])->orderBy('id')->get() as $subscription) {
            DB::table('workspace_subscriptions')->where('id', $subscription->id)->update(['started_on' => $this->began($subscription)]);
        }
    }

    public function down(): void
    {
        Schema::table('workspace_subscriptions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('left_package_id');
        });

        Schema::table('workspace_subscriptions', fn (Blueprint $table) => $table->dropColumn(['started_on', 'left_on', 'left_as']));
        Schema::table('promotions', fn (Blueprint $table) => $table->dropColumn('trial_days'));
        Schema::table('packages', fn (Blueprint $table) => $table->dropColumn('trial_countries'));
    }

    /** The day $subscription began: its trial's first, or the first its first invoice paid for. */
    private function began(object $subscription): ?string
    {
        if ($subscription->status === 'trialing') {
            return $subscription->trial_starts_on;
        }

        $first = DB::table('subscription_invoices')
            ->where('workspace_id', $subscription->workspace_id)
            ->where('kind', 'new')
            ->where('status', 'paid')
            ->orderByDesc('id')
            ->value('period_starts_on');

        $afterTrial = $first && $subscription->trial_ends_on
            && Carbon::parse($subscription->trial_ends_on)->addDay()->isSameDay(Carbon::parse($first));

        return $afterTrial ? $subscription->trial_starts_on : $first;
    }
};
