<?php

use App\Services\User\Apps\CatalogVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 21 Phase H3a: Loyalty's referral programmes (21.28) - each with what
 * the referrer and the new customer they refer are given once a referral
 * qualifies (nothing, a code of their own on one of the business's coupons'
 * terms for so many days, or bonus points in a loyalty programme), what
 * qualifies, its least purchase, waiting period, limits, days and status;
 * each referrer's own code, one a business, which the business may block;
 * and the referrals - a new customer's first sale carrying a code - pending
 * until they qualify. Loyalty's menu gets Referrals, after Gift Cards.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loyalty_referral_programmes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('referrer_reward', 20)->default('none');
            $table->foreignId('referrer_coupon_id')->nullable()->constrained('loyalty_coupons')->nullOnDelete();
            $table->unsignedSmallInteger('referrer_valid_days')->nullable();
            $table->foreignId('referrer_programme_id')->nullable()->constrained('loyalty_programmes')->nullOnDelete();
            $table->unsignedInteger('referrer_points')->nullable();
            $table->string('referred_reward', 20)->default('none');
            $table->foreignId('referred_coupon_id')->nullable()->constrained('loyalty_coupons')->nullOnDelete();
            $table->unsignedSmallInteger('referred_valid_days')->nullable();
            $table->foreignId('referred_programme_id')->nullable()->constrained('loyalty_programmes')->nullOnDelete();
            $table->unsignedInteger('referred_points')->nullable();
            $table->string('qualification', 20)->default('first_purchase');
            $table->decimal('minimum_purchase', 15, 2)->nullable();
            $table->unsignedSmallInteger('waiting_days')->default(14);
            $table->unsignedInteger('per_referrer_limit')->nullable();
            $table->unsignedInteger('total_limit')->nullable();
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->string('status', 20)->default('draft');
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['workspace_id', 'status'], 'loyalty_referral_programmes_status_index');
        });

        Schema::create('loyalty_referral_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained('contacts')->cascadeOnDelete();
            $table->string('code', 20);
            $table->string('source', 20)->default('api');
            $table->timestamp('blocked_at')->nullable();
            $table->string('blocked_reason', 500)->nullable();
            $table->foreignId('blocked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['workspace_id', 'code'], 'loyalty_referral_codes_code_unique');
            $table->unique(['workspace_id', 'contact_id'], 'loyalty_referral_codes_contact_unique');
        });

        Schema::create('loyalty_referrals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('referral_programme_id')->constrained('loyalty_referral_programmes')->cascadeOnDelete();
            $table->foreignId('referral_code_id')->nullable()->constrained('loyalty_referral_codes')->nullOnDelete();
            $table->string('code', 20);
            $table->foreignId('referrer_contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->foreignId('referred_contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->string('channel', 20);
            $table->foreignId('ecommerce_order_id')->nullable()->constrained('ecommerce_orders')->nullOnDelete();
            $table->foreignId('sales_document_id')->nullable()->constrained('sales_documents')->nullOnDelete();
            $table->string('status', 20)->default('pending');
            $table->string('reason', 500)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'status'], 'loyalty_referrals_status_index');
            $table->index(['referral_code_id', 'status'], 'loyalty_referrals_code_index');
            $table->index(['workspace_id', 'referred_contact_id'], 'loyalty_referrals_referred_index');
        });

        // Into a menu that exists, after its last item: a fresh install gets it from AppCatalogSeeder.
        $now  = now();
        $last = DB::table('menu_items')->max('sort_order');

        if ($last !== null && ! DB::table('menu_items')->where('family_key', 'loyalty')->where('route', '/loyalty/referrals')->exists()) {
            DB::table('menu_items')->insert([
                'section' => 'apps', 'family_key' => 'loyalty', 'label' => 'Referrals', 'icon' => 'user-plus', 'route' => '/loyalty/referrals', 'min_edition' => 'lite',
                'permission_key' => 'loyalty.loyalty.view', 'sort_order' => $last + 10, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        CatalogVersion::bump();
    }

    public function down(): void
    {
        DB::table('menu_items')->where('family_key', 'loyalty')->where('route', '/loyalty/referrals')->delete();
        Schema::dropIfExists('loyalty_referrals');
        Schema::dropIfExists('loyalty_referral_codes');
        Schema::dropIfExists('loyalty_referral_programmes');
        CatalogVersion::bump();
    }
};
