<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Doc 20 Phase E4b: a subscription's term and its renewal (section 20.21).
 *
 * - customer_plans.term_periods: its term, in billing periods - none: it runs
 *   until it is cancelled, as before. renewal: as a term ends, a new one
 *   begins by itself (automatic), once someone allowed to renew it says so
 *   (manual), or it expires unless renewed (fixed_term). Kept in each version
 *   with its other terms.
 * - customer_subscriptions: the term and renewal it took from its plan
 *   version (term_periods, renewal); its current term - its number, and the
 *   sequence of its first billing period; renews_on, the day its next term
 *   would begin as the schedule last worked it out (never later: a pause may
 *   push it on); the next term confirmed by hand (renewed_term, by whom,
 *   when, and the customer's confirmation); and its renewal reminder - the
 *   term it was sent for, how (emailed, no_email) and when.
 * - customer_subscription_settings: renewal_notice_days, how many days before
 *   a renewal its customer is reminded - 30 to start, none at 0; and
 *   renewal_confirmation, whether a renewal by hand needs the customer's
 *   confirmation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_plans', function (Blueprint $table) {
            $table->unsignedSmallInteger('term_periods')->nullable()->after('proration');   // none: no term
            $table->string('renewal', 20)->default('automatic')->after('term_periods');     // automatic | manual | fixed_term
        });

        Schema::table('customer_subscriptions', function (Blueprint $table) {
            $table->unsignedSmallInteger('term_periods')->nullable()->after('timing');
            $table->string('renewal', 20)->default('automatic')->after('term_periods');
            $table->unsignedSmallInteger('term_number')->default(1)->after('renewal');
            $table->unsignedInteger('term_sequence')->default(0)->after('term_number');
            $table->date('renews_on')->nullable()->after('term_sequence');
            $table->unsignedSmallInteger('renewed_term')->nullable()->after('renews_on');   // the term whose renewal was confirmed by hand
            $table->foreignId('renewed_by')->nullable()->after('renewed_term')->constrained('users')->nullOnDelete();
            $table->timestamp('renewed_at')->nullable()->after('renewed_by');
            $table->string('renewal_confirmation', 255)->nullable()->after('renewed_at');   // how the customer confirmed it
            $table->unsignedSmallInteger('renewal_notice_term')->nullable()->after('renewal_confirmation');
            $table->string('renewal_notice', 10)->nullable()->after('renewal_notice_term'); // emailed | no_email
            $table->timestamp('renewal_notice_at')->nullable()->after('renewal_notice');
            $table->index(['workspace_id', 'renews_on']);
        });

        Schema::table('customer_subscription_settings', function (Blueprint $table) {
            $table->unsignedSmallInteger('renewal_notice_days')->default(30)->after('price_change_notice_days');
            $table->boolean('renewal_confirmation')->default(false)->after('renewal_notice_days');
        });
    }

    public function down(): void
    {
        // A subscription expired as its term ended stays expired: roll this back only before any term has ended.
        Schema::table('customer_subscription_settings', function (Blueprint $table) {
            $table->dropColumn(['renewal_notice_days', 'renewal_confirmation']);
        });

        Schema::table('customer_subscriptions', function (Blueprint $table) {
            $table->dropIndex(['workspace_id', 'renews_on']);
            $table->dropConstrainedForeignId('renewed_by');
            $table->dropColumn(['term_periods', 'renewal', 'term_number', 'term_sequence', 'renews_on', 'renewed_term', 'renewed_at', 'renewal_confirmation', 'renewal_notice_term', 'renewal_notice', 'renewal_notice_at']);
        });

        Schema::table('customer_plans', function (Blueprint $table) {
            $table->dropColumn(['term_periods', 'renewal']);
        });
    }
};
