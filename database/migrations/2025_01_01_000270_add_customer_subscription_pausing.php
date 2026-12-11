<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Doc 20 Phase E2a: an active subscription paused and resumed (section
 * 20.20) - Paused, 20.10's status: the status column takes it.
 *
 * - customer_subscription_pauses: each pause, kept as its history - the
 *   first day it is paused, why, the day it is expected to resume (the
 *   schedule resumes it then; none: by hand), its billing meanwhile -
 *   stopped, or continued - and its service access (kept or suspended, for
 *   the business to act on), who paused it when; once resumed, the first
 *   day it is active again and who resumed it (none: the schedule). A
 *   billing period that begins inside a pause whose billing is stopped is
 *   never billed - its window kept here, so that holds after it resumes.
 * - such a period is kept as not billed (customer_subscription_periods.status
 *   paused: the column takes it), so its schedule goes on after it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_subscription_pauses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_subscription_id')->constrained()->cascadeOnDelete();
            $table->date('paused_on');                        // the first day it is paused
            $table->date('resumes_on')->nullable();           // resumed by the schedule that day - none: by hand
            $table->date('resumed_on')->nullable();           // the first day it is active again - none while paused
            $table->string('reason', 500);
            $table->string('billing', 10);                    // stop | continue
            $table->string('access', 10);                     // keep | suspend
            $table->foreignId('paused_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('resumed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resumed_at')->nullable();
            $table->timestamps();

            $table->index(['customer_subscription_id', 'resumed_on'], 'customer_subscription_pauses_open');
            $table->index(['workspace_id', 'resumed_on', 'resumes_on'], 'customer_subscription_pauses_resuming');
        });
    }

    public function down(): void
    {
        // Active again, as before; the periods kept as not billed go - nothing billed them.
        DB::table('customer_subscriptions')->where('status', 'paused')->update(['status' => 'active']);
        DB::table('customer_subscription_periods')->where('status', 'paused')->delete();

        Schema::dropIfExists('customer_subscription_pauses');
    }
};
