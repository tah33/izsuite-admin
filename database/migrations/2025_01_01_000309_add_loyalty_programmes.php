<?php

use App\Services\User\Apps\CatalogVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 21 Phase F1a: the Loyalty app on, with its programmes (21.20, 21.22).
 *
 * A programme says what its points are called, when and where it issues
 * them - its days, locations, sales channels and customers - how they are
 * earned: for spending, by its rules, less what it leaves out; when they
 * become usable, when they expire, what they are worth when redeemed (Phase
 * G) and its terms. It goes from a draft to active, paused, ended and
 * archived. Loyalty needs Sales Lite: its points come from sales.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loyalty_programmes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('points_name', 30);                          // what its points are called: Points, Stars
            $table->string('status', 20)->default('draft');             // draft | active | paused | ended | archived
            $table->date('starts_on')->nullable();                      // the first day it issues points
            $table->date('ends_on')->nullable();                        // its last; none, until it is ended
            $table->boolean('all_locations')->default(true);            // else those in loyalty_programme_locations
            $table->json('channels');                                   // where its sales come from: sales, pos, store, subscriptions
            $table->boolean('all_customers')->default(true);            // else the customer groups in loyalty_programme_groups
            $table->unsignedInteger('earn_points')->nullable();         // earned for every earn_per of eligible sales value, in the base currency
            $table->decimal('earn_per', 14, 2)->nullable();
            $table->boolean('exclude_tax')->default(true);              // what eligible sales value leaves out
            $table->boolean('exclude_shipping')->default(true);
            $table->boolean('exclude_discounts')->default(true);        // earned on the price after discounts, else before them
            $table->boolean('exclude_gift_cards')->default(true);
            $table->unsignedSmallInteger('return_days')->nullable();    // pending until the sale is paid and, with these, this many days after it
            $table->unsignedSmallInteger('expiry_months')->nullable();  // points expire this many months after they are usable; none, never
            $table->unsignedInteger('redeem_points')->nullable();       // Phase G: this many points are worth redeem_value of the base currency
            $table->decimal('redeem_value', 14, 2)->nullable();
            $table->unsignedInteger('redeem_minimum')->nullable();      // the fewest redeemed at once
            $table->unsignedTinyInteger('redeem_max_percent')->nullable(); // the most of a sale paid with points
            $table->text('terms')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('activated_at')->nullable();              // first made active: kept from then, never deleted
            $table->timestamp('paused_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'status']);
        });

        Schema::create('loyalty_programme_locations', function (Blueprint $table) {
            $table->foreignId('programme_id')->constrained('loyalty_programmes')->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();

            $table->primary(['programme_id', 'location_id']);
        });

        Schema::create('loyalty_programme_groups', function (Blueprint $table) {
            $table->foreignId('programme_id')->constrained('loyalty_programmes')->cascadeOnDelete();
            $table->foreignId('customer_group_id')->constrained()->cascadeOnDelete();

            $table->primary(['programme_id', 'customer_group_id']);
        });

        // Its earning rules beyond spending: points for an item, a category or a brand bought, a quantity, a first purchase, joining, a birthday.
        Schema::create('loyalty_earning_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('programme_id')->constrained('loyalty_programmes')->cascadeOnDelete();
            $table->string('kind', 20);                                 // item | category | brand | quantity | first_purchase | joining | birthday
            $table->foreignId('item_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('item_category_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('item_brand_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('min_quantity')->nullable();        // quantity: the fewest units in one sale
            $table->unsignedInteger('points');                          // for each unit of an item, category or brand; else once
            $table->timestamps();
        });

        // What earns no points: an item, a category or a brand.
        Schema::create('loyalty_programme_exclusions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('programme_id')->constrained('loyalty_programmes')->cascadeOnDelete();
            $table->foreignId('item_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('item_category_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('item_brand_id')->nullable()->constrained()->cascadeOnDelete();
            $table->timestamps();
        });

        $now = now();
        $app = DB::table('apps')->where('app_key', 'loyalty')->first();

        if ($app) {
            DB::table('apps')->where('id', $app->id)->where('status', 'coming_soon')->update(['status' => 'available', 'updated_at' => $now]);

            if (! DB::table('app_dependencies')->where('app_id', $app->id)->where('requires_family', 'sales')->exists()) {
                DB::table('app_dependencies')->insert(['app_id' => $app->id, 'requires_family' => 'sales', 'min_edition' => 'lite', 'created_at' => $now, 'updated_at' => $now]);
            }
        }

        // Into a menu that exists, after its last item: a fresh install gets it from AppCatalogSeeder.
        $last = DB::table('menu_items')->max('sort_order');

        if ($last !== null && ! DB::table('menu_items')->where('family_key', 'loyalty')->where('route', '/loyalty/programmes')->exists()) {
            DB::table('menu_items')->insert([
                'section' => 'apps', 'family_key' => 'loyalty', 'label' => 'Programmes', 'icon' => 'award', 'route' => '/loyalty/programmes', 'min_edition' => 'lite',
                'permission_key' => 'loyalty.loyalty.view', 'sort_order' => $last + 10, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        CatalogVersion::bump();
    }

    public function down(): void
    {
        DB::table('menu_items')->where('family_key', 'loyalty')->where('route', '/loyalty/programmes')->delete();

        $app = DB::table('apps')->where('app_key', 'loyalty')->first();

        if ($app) {
            DB::table('app_dependencies')->where('app_id', $app->id)->where('requires_family', 'sales')->delete();
            DB::table('apps')->where('id', $app->id)->where('status', 'available')->update(['status' => 'coming_soon', 'updated_at' => now()]);
        }

        Schema::dropIfExists('loyalty_programme_exclusions');
        Schema::dropIfExists('loyalty_earning_rules');
        Schema::dropIfExists('loyalty_programme_groups');
        Schema::dropIfExists('loyalty_programme_locations');
        Schema::dropIfExists('loyalty_programmes');
        CatalogVersion::bump();
    }
};
