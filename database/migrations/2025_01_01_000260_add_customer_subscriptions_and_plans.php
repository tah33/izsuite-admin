<?php

use App\Services\User\Apps\CatalogVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 20 Phase A1: Customer Subscriptions comes on. The Apps Center offers
 * Subscriptions - it was coming soon - where an admin has not changed it
 * since, needing Sales Lite.
 *
 * Settings → Customer Subscriptions (section 20.33) keeps the prefix of the
 * subscriptions' numbers and what a new plan starts with: its billing
 * interval and timing.
 *
 * Its plans (sections 20.5 to 20.8): each a code unique in the business, a
 * name, a status (Draft, Active, Inactive or Archived), a currency, a billing
 * interval - so many days, weeks, months or years - billed in advance or in
 * arrears, and its lines: items at a fixed price each period, or at a price
 * per unit of the subscription's quantity. A plan's billing model follows
 * from its lines. Once a plan has been active its changes are versioned: each
 * version keeps the plan's terms as they were. Subscriptions' menu gains
 * Plans.
 *
 * The tables are customer_*, apart from izSuite's own package billing
 * (plans, subscriptions), which never appears here (section 20.2).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_subscription_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('subscription_prefix', 20)->default('SUB-');
            $table->unsignedSmallInteger('default_interval_count')->default(1);
            $table->string('default_interval_unit', 10)->default('month');                // day | week | month | year
            $table->string('default_timing', 10)->default('advance');                      // advance | arrears
            $table->timestamps();
        });

        Schema::create('customer_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('code', 40);
            $table->string('name', 100);
            $table->text('description')->nullable();                                       // its public description
            $table->string('status', 20)->default('draft');                                // draft | active | inactive | archived
            $table->string('billing_model', 20)->default('fixed');                         // fixed | per_unit | hybrid: from its lines
            $table->char('currency', 3);
            $table->unsignedSmallInteger('interval_count')->default(1);
            $table->string('interval_unit', 10)->default('month');                         // day | week | month | year
            $table->string('timing', 10)->default('advance');                              // advance | arrears
            $table->unsignedSmallInteger('payment_terms')->nullable();                     // days; null: the customer's or the business's
            $table->text('notes')->nullable();                                             // notes and terms
            $table->decimal('amount', 15, 2)->default(0);                                  // each period, its lines at their starting quantities
            $table->unsignedInteger('version')->default(1);
            $table->timestamp('activated_at')->nullable();                                 // first made active: its versions start
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['workspace_id', 'code']);
            $table->index(['workspace_id', 'status']);
        });

        Schema::create('customer_plan_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_plan_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained('items');                            // an item on a plan is not deleted
            $table->string('description', 500)->nullable();
            $table->string('billing_model', 20)->default('fixed');                         // fixed | per_unit
            $table->decimal('quantity', 15, 3)->default(1);
            $table->decimal('unit_price', 15, 2);
            $table->unsignedSmallInteger('position')->default(1);
            $table->timestamps();
        });

        Schema::create('customer_plan_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_plan_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->json('snapshot');                                                      // its terms and lines as they were
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['customer_plan_id', 'version']);
        });

        $now = now();
        $app = DB::table('apps')->where('app_key', 'subscriptions')->first();

        if ($app) {
            DB::table('apps')->where('id', $app->id)->where('status', 'coming_soon')->update(['status' => 'available', 'updated_at' => $now]);

            if (! DB::table('app_dependencies')->where('app_id', $app->id)->where('requires_family', 'sales')->exists()) {
                DB::table('app_dependencies')->insert(['app_id' => $app->id, 'requires_family' => 'sales', 'min_edition' => 'lite', 'created_at' => $now, 'updated_at' => $now]);
            }
        }

        // Into a menu that exists, after its last item: a fresh install gets it from AppCatalogSeeder.
        $last = DB::table('menu_items')->max('sort_order');

        if ($last !== null && ! DB::table('menu_items')->where('family_key', 'subscriptions')->where('route', '/subscriptions/plans')->exists()) {
            DB::table('menu_items')->insert([
                'section' => 'apps', 'family_key' => 'subscriptions', 'label' => 'Plans', 'icon' => 'layers', 'route' => '/subscriptions/plans', 'min_edition' => 'lite',
                'permission_key' => 'subscriptions.subscriptions.view', 'sort_order' => $last + 10, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        CatalogVersion::bump();
    }

    public function down(): void
    {
        DB::table('menu_items')->where('family_key', 'subscriptions')->where('route', '/subscriptions/plans')->delete();

        $app = DB::table('apps')->where('app_key', 'subscriptions')->first();

        if ($app) {
            DB::table('app_dependencies')->where('app_id', $app->id)->where('requires_family', 'sales')->delete();
            DB::table('apps')->where('id', $app->id)->where('status', 'available')->update(['status' => 'coming_soon', 'updated_at' => now()]);
        }

        CatalogVersion::bump();

        Schema::dropIfExists('customer_plan_versions');
        Schema::dropIfExists('customer_plan_lines');
        Schema::dropIfExists('customer_plans');
        Schema::dropIfExists('customer_subscription_settings');
    }
};
