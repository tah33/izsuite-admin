<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 21 Phase G4a: what else a loyalty programme's points buy (21.24).
 *
 * A programme's rewards: each a name, the points it takes and what it gives -
 * a percentage off with its most, an amount off, free shipping or a free
 * item, each as a single-use code of the member's own lasting so many days,
 * or another benefit the business gives by hand - active or inactive. Each
 * reward a member redeems is kept with the points it took and the code it
 * issued: a Loyalty coupon for their contact alone (`contact_id`), kept off
 * the coupons' list. Cancelled while its code is unused, its points are
 * given back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loyalty_rewards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('programme_id')->constrained('loyalty_programmes')->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('description', 500)->nullable();
            $table->unsignedInteger('points');                          // what it takes
            $table->string('kind', 20);                                 // percentage | amount | free_shipping | free_item | benefit
            $table->decimal('value', 14, 2)->nullable();                // a percentage's or an amount's
            $table->decimal('max_discount', 14, 2)->nullable();         // a percentage's most, in the base currency
            $table->foreignId('item_id')->nullable()->constrained('items')->nullOnDelete();   // a free item's
            $table->decimal('minimum', 14, 2)->nullable();              // the least its code's sale comes to
            $table->unsignedSmallInteger('valid_days')->nullable();     // its code's days, from the day it is redeemed; none: no last day
            $table->string('status', 20)->default('active');            // active | inactive
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['programme_id', 'points']);
        });

        Schema::create('loyalty_reward_redemptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('reward_id')->constrained('loyalty_rewards')->cascadeOnDelete();
            $table->foreignId('membership_id')->constrained('loyalty_memberships')->cascadeOnDelete();
            $table->foreignId('coupon_id')->nullable()->constrained('loyalty_coupons')->nullOnDelete();   // the code it issued
            $table->unsignedInteger('points');                          // what it took
            $table->string('status', 20);                               // issued | given | cancelled
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['membership_id', 'id']);
        });

        Schema::table('loyalty_coupons', function (Blueprint $table) {
            // A code of one customer's own - a reward's - else for every customer or its groups'.
            $table->foreignId('contact_id')->nullable()->after('all_customers')->constrained('contacts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('loyalty_coupons', function (Blueprint $table) {
            $table->dropConstrainedForeignId('contact_id');
        });
        Schema::dropIfExists('loyalty_reward_redemptions');
        Schema::dropIfExists('loyalty_rewards');
    }
};
