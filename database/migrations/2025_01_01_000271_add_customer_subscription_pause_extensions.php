<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Doc 20 Phase E2b: a pause whose billing extends the subscription's term
 * (section 20.20's "Extend the Subscription term" - customer_subscription_pauses.billing
 * takes extend). Nothing is billed while it is paused; as it resumes, its
 * billing days move on by the days it was paused - its billing re-anchored:
 *
 * - extended_sequence, extended_from, extended_days: the billing period it
 *   was paused in - under way, or invoiced already - which goes on after it
 *   resumes for the days it had left: its number, its first day, and its own
 *   days (its days paused not counted). None: no period was under way - the
 *   next begins as it resumes.
 * - anchor_on, anchor_sequence: from then on its periods are worked out from
 *   anchor_on, period anchor_sequence beginning on it - the day after the
 *   period extended ends.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_subscription_pauses', function (Blueprint $table) {
            $table->unsignedInteger('extended_sequence')->nullable()->after('access');
            $table->date('extended_from')->nullable()->after('extended_sequence');
            $table->unsignedInteger('extended_days')->nullable()->after('extended_from');
            $table->date('anchor_on')->nullable()->after('extended_days');
            $table->unsignedInteger('anchor_sequence')->nullable()->after('anchor_on');
        });
    }

    public function down(): void
    {
        // A pause that extended a term reads as one whose billing stopped: its re-anchoring is gone, so are the columns.
        DB::table('customer_subscription_pauses')->where('billing', 'extend')->update(['billing' => 'stop']);

        Schema::table('customer_subscription_pauses', function (Blueprint $table) {
            $table->dropColumn(['extended_sequence', 'extended_from', 'extended_days', 'anchor_on', 'anchor_sequence']);
        });
    }
};
