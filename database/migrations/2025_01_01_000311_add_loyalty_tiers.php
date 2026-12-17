<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 21 Phase F3a: loyalty tiers (21.25).
 *
 * A programme's tiers, each at a level of its own - 1 the first - with what
 * qualifies a member for it: their eligible spending, points earned or
 * purchases over a measurement period, an active subscription, or a user's
 * approval; a points multiplier; how it is reached and lost - at once or at
 * the start of a month, at the daily review after a grace period or never -
 * its benefits, and whether it is active.
 *
 * A membership's tier, since when, the last day of its grace, whether a user
 * set it, and the day it was last reviewed. Every change of tier is kept. A
 * sale's pending entries keep what the sale was worth - its eligible value
 * in the base currency - for the spending a tier counts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loyalty_tiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('programme_id')->constrained('loyalty_programmes')->cascadeOnDelete();
            $table->unsignedTinyInteger('level');                                // 1, the first, to 10
            $table->string('name', 50);
            $table->string('basis', 20);                                         // spending | points | purchases | subscription | custom
            $table->decimal('threshold', 15, 2)->default(0);                     // how much of its basis qualifies
            $table->unsignedTinyInteger('period_months')->nullable();            // the last so many months; none: since joining
            $table->decimal('multiplier', 4, 2)->default(1);                     // a sale's points, times this
            $table->string('upgrade', 20)->default('immediate');                 // immediate | monthly
            $table->string('downgrade', 20)->default('review');                  // review | never
            $table->unsignedSmallInteger('grace_days')->default(0);              // kept so long once no longer qualifying
            $table->text('benefits')->nullable();
            $table->string('status', 20)->default('active');                     // active | inactive
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['programme_id', 'level']);
            $table->unique(['programme_id', 'name']);
        });

        Schema::table('loyalty_programmes', function (Blueprint $table) {
            $table->boolean('notify_tier_changes')->default(true)->after('expiry_months');   // its members told their new tier by e-mail
        });

        Schema::table('loyalty_memberships', function (Blueprint $table) {
            $table->foreignId('tier_id')->nullable()->after('status')->constrained('loyalty_tiers')->nullOnDelete();
            $table->date('tier_since')->nullable()->after('tier_id');           // in the business's time zone
            $table->date('tier_grace_until')->nullable()->after('tier_since');  // the last day kept, no longer qualifying
            $table->boolean('tier_by_hand')->default(false)->after('tier_grace_until');
            $table->date('tier_reviewed_on')->nullable()->after('tier_by_hand');
        });

        Schema::table('loyalty_point_entries', function (Blueprint $table) {
            $table->decimal('value', 15, 2)->nullable()->after('pending');      // a sale's pending entry: what it was worth, in the base currency
        });

        Schema::create('loyalty_tier_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('membership_id')->constrained('loyalty_memberships')->cascadeOnDelete();
            $table->foreignId('programme_id')->constrained('loyalty_programmes')->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained('contacts');
            $table->foreignId('from_tier_id')->nullable()->constrained('loyalty_tiers')->nullOnDelete();
            $table->foreignId('to_tier_id')->nullable()->constrained('loyalty_tiers')->nullOnDelete();
            $table->string('direction', 10);                                     // up | down
            $table->decimal('measured', 15, 2)->nullable();                      // the new tier's basis, as measured then
            $table->string('reason', 500)->nullable();
            $table->date('occurred_on');                                         // in the business's time zone
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('source', 20);                                        // api | scheduler | system
            $table->timestamp('created_at')->nullable();

            $table->index(['workspace_id', 'created_at']);
            $table->index(['membership_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loyalty_tier_changes');

        Schema::table('loyalty_point_entries', function (Blueprint $table) {
            $table->dropColumn('value');
        });

        Schema::table('loyalty_memberships', function (Blueprint $table) {
            $table->dropConstrainedForeignId('tier_id');
            $table->dropColumn(['tier_since', 'tier_grace_until', 'tier_by_hand', 'tier_reviewed_on']);
        });

        Schema::table('loyalty_programmes', function (Blueprint $table) {
            $table->dropColumn('notify_tier_changes');
        });

        Schema::dropIfExists('loyalty_tiers');
    }
};
