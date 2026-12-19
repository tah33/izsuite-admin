<?php

use App\Services\User\Apps\CatalogVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 21 Phase H1a: Loyalty's gift cards (21.27) - each with its number, its
 * code kept encrypted and found by its hash, shown by its last four, its
 * value and balance in the currency it was issued in, its status, days and
 * customer - and each one's history, its entries never changed. Loyalty's
 * menu gets Gift Cards, after Coupons.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loyalty_gift_cards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('number', 20);
            $table->text('code');
            $table->char('code_hash', 64);
            $table->char('last4', 4);
            $table->char('currency', 3);
            $table->decimal('initial_value', 15, 2);
            $table->decimal('balance', 15, 2);
            $table->string('status', 20)->default('active');
            $table->date('issued_on');
            $table->timestamp('activated_at')->nullable();
            $table->date('expires_on')->nullable();
            $table->foreignId('contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->string('source', 20)->default('api');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['workspace_id', 'number'], 'loyalty_gift_cards_number_unique');
            $table->unique(['workspace_id', 'code_hash'], 'loyalty_gift_cards_code_unique');
            $table->index(['workspace_id', 'status'], 'loyalty_gift_cards_status_index');
            $table->index(['workspace_id', 'last4'], 'loyalty_gift_cards_last4_index');
        });

        Schema::create('loyalty_gift_card_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('gift_card_id')->constrained('loyalty_gift_cards')->cascadeOnDelete();
            $table->string('type', 20);
            $table->decimal('amount', 15, 2);
            $table->decimal('balance_after', 15, 2);
            $table->string('reason', 500)->nullable();
            $table->string('source', 20)->default('api');
            $table->date('occurred_on');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->index(['gift_card_id', 'id'], 'loyalty_gift_card_entries_card_index');
        });

        // Into a menu that exists, after its last item: a fresh install gets it from AppCatalogSeeder.
        $now  = now();
        $last = DB::table('menu_items')->max('sort_order');

        if ($last !== null && ! DB::table('menu_items')->where('family_key', 'loyalty')->where('route', '/loyalty/gift-cards')->exists()) {
            DB::table('menu_items')->insert([
                'section' => 'apps', 'family_key' => 'loyalty', 'label' => 'Gift Cards', 'icon' => 'gift', 'route' => '/loyalty/gift-cards', 'min_edition' => 'lite',
                'permission_key' => 'loyalty.loyalty.view', 'sort_order' => $last + 10, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        CatalogVersion::bump();
    }

    public function down(): void
    {
        DB::table('menu_items')->where('family_key', 'loyalty')->where('route', '/loyalty/gift-cards')->delete();

        Schema::dropIfExists('loyalty_gift_card_entries');
        Schema::dropIfExists('loyalty_gift_cards');

        CatalogVersion::bump();
    }
};
