<?php

use App\Services\User\Apps\CatalogVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 19 Phase I1a - return requests (section 19.33):
 *
 * - ecommerce_settings.return_days: for how many days after an order's
 *   products reach the customer they may ask to return them (30; none: the
 *   store takes no return requests online);
 * - ecommerce_returns: a customer's request to return some of an order's
 *   products, numbered RMA-00001 - why, what they would like and their
 *   comments - and the business's answer: approved with its instructions,
 *   or rejected with its reason;
 * - ecommerce_return_lines: its products, each an order line and how many;
 * - eCommerce's Returns menu item, after Orders.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ecommerce_settings', function (Blueprint $table) {
            $table->unsignedSmallInteger('return_days')->nullable()->default(30)->after('quote_request_files');
        });

        Schema::create('ecommerce_returns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('storefront_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ecommerce_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('storefront_customer_id')->nullable()->constrained()->nullOnDelete();  // the account it was asked from
            $table->string('number', 30);
            $table->string('status', 20);                                                           // requested, approved, rejected
            $table->string('reason', 30);
            $table->string('resolution', 20);                                                       // what the customer would like
            $table->text('comments')->nullable();
            $table->text('instructions')->nullable();                                               // the business's, as it approves
            $table->text('rejection_reason')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['workspace_id', 'number']);
            $table->index(['workspace_id', 'created_at']);
        });

        Schema::create('ecommerce_return_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ecommerce_return_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ecommerce_order_line_id')->constrained()->cascadeOnDelete();
            $table->string('title');                                                                 // the product and its options, as ordered
            $table->decimal('quantity', 15, 3);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });

        // Into a menu that exists, after Orders: a fresh install gets it from AppCatalogSeeder.
        $orders = DB::table('menu_items')->where('family_key', 'ecommerce')->where('route', '/ecommerce/orders')->value('sort_order');

        if ($orders !== null && ! DB::table('menu_items')->where('family_key', 'ecommerce')->where('route', '/ecommerce/returns')->exists()) {
            DB::table('menu_items')->insert([
                'section' => 'apps', 'family_key' => 'ecommerce', 'label' => 'Returns', 'icon' => 'undo-2', 'route' => '/ecommerce/returns', 'min_edition' => 'lite',
                'permission_key' => 'ecommerce.orders.view', 'sort_order' => $orders + 2, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        CatalogVersion::bump();
    }

    public function down(): void
    {
        DB::table('menu_items')->where('family_key', 'ecommerce')->where('route', '/ecommerce/returns')->delete();
        CatalogVersion::bump();

        Schema::dropIfExists('ecommerce_return_lines');
        Schema::dropIfExists('ecommerce_returns');

        Schema::table('ecommerce_settings', function (Blueprint $table) {
            $table->dropColumn('return_days');
        });
    }
};
