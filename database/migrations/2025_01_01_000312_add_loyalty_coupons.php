<?php

use App\Services\User\Apps\CatalogVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 21 Phase G1a: Loyalty's coupons (21.26).
 *
 * A coupon has a name and a code - one across the coupons and eCommerce's
 * discount codes - what it takes off: a percentage with its most, an
 * amount, or the shipping; its first and last days; its customers - every
 * one or chosen groups - its channels; the whole sale or chosen items,
 * categories and brands; the least the sale must come to; its uses in all
 * and by one customer; and whether it goes with other discounts. It is a
 * draft, active or disabled, shown scheduled before its first day and
 * expired after its last. Phase G2a applies it to sales.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loyalty_coupons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('code', 40);                                 // in capitals: letters, digits and dashes
            $table->string('discount_type', 20);                        // percentage | amount | free_shipping
            $table->decimal('discount_value', 14, 2)->nullable();       // none for free shipping
            $table->decimal('max_discount', 14, 2)->nullable();         // a percentage's most, in the base currency
            $table->date('starts_on')->nullable();                      // none: from when it is active
            $table->date('ends_on')->nullable();                        // none: until it is disabled
            $table->json('channels');                                   // sales | pos | store
            $table->boolean('all_customers')->default(true);            // else its groups'
            $table->boolean('all_items')->default(true);                // else its items, categories and brands
            $table->decimal('minimum', 14, 2)->nullable();              // the least the sale comes to, in the base currency
            $table->unsignedInteger('usage_limit')->nullable();         // uses in all
            $table->unsignedInteger('per_customer_limit')->nullable();  // uses by one customer
            $table->boolean('combines')->default(false);                // goes with other discounts
            $table->string('status', 20)->default('draft');             // draft | active | disabled
            $table->timestamp('activated_at')->nullable();              // first made active: kept from then on
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['workspace_id', 'code']);
            $table->index(['workspace_id', 'status']);
        });

        Schema::create('loyalty_coupon_groups', function (Blueprint $table) {
            $table->foreignId('coupon_id')->constrained('loyalty_coupons')->cascadeOnDelete();
            $table->foreignId('customer_group_id')->constrained()->cascadeOnDelete();

            $table->primary(['coupon_id', 'customer_group_id']);
        });

        // What it is for, when not the whole sale: one item, category or brand a row.
        Schema::create('loyalty_coupon_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('coupon_id')->constrained('loyalty_coupons')->cascadeOnDelete();
            $table->foreignId('item_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('item_category_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('item_brand_id')->nullable()->constrained()->cascadeOnDelete();
            $table->timestamps();
        });

        // Into a menu that exists, after its last item: a fresh install gets it from AppCatalogSeeder.
        $now  = now();
        $last = DB::table('menu_items')->max('sort_order');

        if ($last !== null && ! DB::table('menu_items')->where('family_key', 'loyalty')->where('route', '/loyalty/coupons')->exists()) {
            DB::table('menu_items')->insert([
                'section' => 'apps', 'family_key' => 'loyalty', 'label' => 'Coupons', 'icon' => 'ticket', 'route' => '/loyalty/coupons', 'min_edition' => 'lite',
                'permission_key' => 'loyalty.loyalty.view', 'sort_order' => $last + 10, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        CatalogVersion::bump();
    }

    public function down(): void
    {
        DB::table('menu_items')->where('family_key', 'loyalty')->where('route', '/loyalty/coupons')->delete();

        Schema::dropIfExists('loyalty_coupon_items');
        Schema::dropIfExists('loyalty_coupon_groups');
        Schema::dropIfExists('loyalty_coupons');

        CatalogVersion::bump();
    }
};
