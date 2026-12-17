<?php

use App\Services\User\Apps\CatalogVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 21 Phase F2a: loyalty members and their points (21.21, 21.23).
 *
 * A membership is a customer in a programme: its number - LM-00001 onwards
 * within its business - the day they joined, its status - active, suspended
 * or closed - and its points: available, pending, redeemed and expired. A
 * contact with a membership is not deleted.
 *
 * Every movement of its points is an entry in its ledger, never changed once
 * written, with its balances after it. Points that become available are a
 * lot of their own, with the day they expire; points that leave are taken
 * from the lots that expire soonest.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loyalty_memberships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('programme_id')->constrained('loyalty_programmes')->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained('contacts');           // a contact with a membership is not deleted
            $table->string('number', 20);                                        // LM-00001
            $table->string('status', 20)->default('active');                     // active | suspended | closed
            $table->date('joined_on');                                           // in the business's time zone
            $table->integer('available_points')->default(0);
            $table->unsignedInteger('pending_points')->default(0);
            $table->unsignedInteger('redeemed_points')->default(0);
            $table->unsignedInteger('expired_points')->default(0);
            $table->string('status_reason', 500)->nullable();                    // why it was suspended or closed
            $table->timestamp('suspended_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['workspace_id', 'number']);
            $table->index(['programme_id', 'status']);
            $table->index(['contact_id', 'programme_id']);
        });

        Schema::create('loyalty_point_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('membership_id')->constrained('loyalty_memberships')->cascadeOnDelete();
            $table->foreignId('programme_id')->constrained('loyalty_programmes')->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained('contacts');
            $table->string('type', 20);                                          // earned | pending | activated | redeemed | reversed | expired | adjustment
            $table->string('rule', 20)->nullable();                              // what earned them: joining, birthday
            $table->integer('points')->default(0);                               // to its available points
            $table->integer('pending')->default(0);                              // to its pending points
            $table->integer('balance');                                          // its available points after it
            $table->integer('pending_balance');                                  // its pending points after it
            $table->foreignId('sales_document_id')->nullable()->constrained('sales_documents')->nullOnDelete();
            $table->date('occurred_on');                                         // in the business's time zone
            $table->date('expires_on')->nullable();                              // the day the points it adds expire
            $table->string('reason', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('source', 20);                                        // api | scheduler
            $table->timestamp('created_at')->nullable();

            $table->index(['membership_id', 'id']);
            $table->index(['membership_id', 'rule', 'occurred_on']);
        });

        Schema::create('loyalty_point_lots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('membership_id')->constrained('loyalty_memberships')->cascadeOnDelete();
            $table->foreignId('entry_id')->constrained('loyalty_point_entries')->cascadeOnDelete();
            $table->unsignedInteger('points');                                   // as they became available
            $table->unsignedInteger('remaining');                                // not yet used or expired
            $table->date('expires_on')->nullable();                              // none: they never expire
            $table->timestamps();

            $table->index(['membership_id', 'remaining']);
            $table->index(['remaining', 'expires_on']);
        });

        // Into a menu that exists, after its last item: a fresh install gets it from AppCatalogSeeder.
        $now  = now();
        $last = DB::table('menu_items')->max('sort_order');

        if ($last !== null && ! DB::table('menu_items')->where('family_key', 'loyalty')->where('route', '/loyalty/members')->exists()) {
            DB::table('menu_items')->insert([
                'section' => 'apps', 'family_key' => 'loyalty', 'label' => 'Members', 'icon' => 'id-card', 'route' => '/loyalty/members', 'min_edition' => 'lite',
                'permission_key' => 'loyalty.loyalty.view', 'sort_order' => $last + 10, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        CatalogVersion::bump();
    }

    public function down(): void
    {
        DB::table('menu_items')->where('family_key', 'loyalty')->where('route', '/loyalty/members')->delete();

        Schema::dropIfExists('loyalty_point_lots');
        Schema::dropIfExists('loyalty_point_entries');
        Schema::dropIfExists('loyalty_memberships');

        DB::table('workspace_sequences')->where('name', 'loyalty_member')->delete();

        CatalogVersion::bump();
    }
};
