<?php

use App\Services\User\Apps\CatalogVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 19 Phase I4a - product reviews (sections 19.34 and 19.37):
 *
 * - ecommerce_settings.product_reviews: whether the storefronts take and show
 *   reviews - off (to start), each waiting for moderation, or published at
 *   once - and review_held_words: words that hold a review for moderation
 *   even when reviews are published at once;
 * - ecommerce_reviews: a signed-in customer's rating and words on a product,
 *   one each, and where it stands - Pending, Published, Rejected (its reason
 *   kept) or Archived - with why it was held and who moderated it;
 * - eCommerce's Reviews menu item, after Discounts, under Moderate Reviews.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ecommerce_settings', function (Blueprint $table) {
            $table->string('product_reviews', 12)->default('off')->after('return_days');   // off, moderated, immediate
            $table->text('review_held_words')->nullable()->after('product_reviews');
        });

        Schema::create('ecommerce_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('storefront_id')->nullable()->constrained()->nullOnDelete();                  // where it was written
            $table->foreignId('catalog_product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('storefront_customer_id')->nullable()->constrained()->nullOnDelete();         // the account that wrote it
            $table->string('customer_name', 150);                                                          // the account's, as it was
            $table->string('customer_email', 255);
            $table->unsignedTinyInteger('rating');                                                          // 1 to 5
            $table->string('title', 100)->nullable();
            $table->text('body');
            $table->string('status', 20);                                                                   // pending, published, rejected, archived
            $table->string('held_for', 20)->nullable();                                                     // why it waited, though published at once: link, words
            $table->text('rejection_reason')->nullable();
            $table->timestamp('moderated_at')->nullable();
            $table->foreignId('moderated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // One each: Laravel's own names would pass MySQL's 64 characters.
            $table->unique(['catalog_product_id', 'storefront_customer_id'], 'ecommerce_reviews_product_customer_unique');
            $table->index(['catalog_product_id', 'status', 'created_at'], 'ecommerce_reviews_product_status_index');
            $table->index(['workspace_id', 'created_at']);
        });

        // Into a menu that exists, after Discounts - last, as 19.3 lists it: a fresh install gets it from AppCatalogSeeder.
        $discounts = DB::table('menu_items')->where('family_key', 'ecommerce')->where('route', '/ecommerce/discounts')->value('sort_order');

        if ($discounts !== null && ! DB::table('menu_items')->where('family_key', 'ecommerce')->where('route', '/ecommerce/reviews')->exists()) {
            DB::table('menu_items')->insert([
                'section' => 'apps', 'family_key' => 'ecommerce', 'label' => 'Reviews', 'icon' => 'star', 'route' => '/ecommerce/reviews', 'min_edition' => 'lite',
                'permission_key' => 'ecommerce.reviews.moderate', 'sort_order' => $discounts + 2, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        CatalogVersion::bump();
    }

    public function down(): void
    {
        DB::table('menu_items')->where('family_key', 'ecommerce')->where('route', '/ecommerce/reviews')->delete();
        CatalogVersion::bump();

        Schema::dropIfExists('ecommerce_reviews');

        Schema::table('ecommerce_settings', function (Blueprint $table) {
            $table->dropColumn(['product_reviews', 'review_held_words']);
        });
    }
};
