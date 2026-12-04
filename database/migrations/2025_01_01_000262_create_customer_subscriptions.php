<?php

use App\Services\User\Apps\CatalogVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 20 Phase B1: customer subscriptions (sections 20.9 to 20.12).
 *
 * A subscription is a customer's (a contact's) to one of the business's
 * plans, at one location, in the plan's currency, numbered by Settings →
 * Customer Subscriptions' prefix (SUB-00001). It keeps the lines of the plan
 * version it was made on - each per-unit or tiered line at its own quantity -
 * and the add-ons the customer took, with the plan's interval and timing; it
 * is billed from its start date, its first full period starting on its
 * billing anchor. It is made as a draft, or activated: activation keeps who
 * did it, when, from where, how the customer agreed and the plan version, and
 * sets the day its first invoice is due.
 *
 * Settings → Customer Subscriptions gains how a new subscription's invoices
 * are made (a draft for review, issued, or issued and e-mailed - Phase C), and
 * Subscriptions' menu gains Subscriptions, after Plans (20.3).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_subscription_settings', function (Blueprint $table) {
            $table->string('default_invoice_method', 20)->default('draft')->after('default_timing'); // draft | issue | issue_email
        });

        Schema::create('customer_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('number', 30);
            $table->foreignId('contact_id')->constrained('contacts');                      // a contact with subscriptions is not deleted
            $table->foreignId('customer_plan_id')->constrained('customer_plans');          // a plan once active is never deleted
            $table->unsignedInteger('plan_version');                                       // the plan version its lines came from: the agreed one, once active
            $table->foreignId('location_id')->constrained('locations');
            $table->char('currency', 3);
            $table->string('status', 30)->default('draft');                                // draft | active (Phase B1)
            $table->date('start_date');
            $table->date('anchor_date');                                                   // its first full billing period starts on it
            $table->unsignedSmallInteger('interval_count');                                // the plan version's
            $table->string('interval_unit', 10);
            $table->string('timing', 10);
            $table->string('invoice_method', 20)->default('draft');                        // draft | issue | issue_email
            $table->string('payment_collection', 20)->default('manual');                   // manual: payments recorded against each invoice
            $table->unsignedSmallInteger('payment_terms')->nullable();                     // days; null: the customer's or the business's
            $table->string('customer_reference', 100)->nullable();
            $table->text('notes')->nullable();
            $table->decimal('amount', 15, 2)->default(0);                                  // each period's recurring charges, before tax: usage and one-time add-ons aside
            $table->date('next_invoice_date')->nullable();                                 // from its activation: when its next recurring invoice is due
            $table->timestamp('activated_at')->nullable();
            $table->foreignId('activated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('activation_source', 30)->nullable();                           // manual
            $table->string('agreement', 255)->nullable();                                  // how the customer agreed to it
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['workspace_id', 'number']);
            $table->index(['workspace_id', 'status']);
            $table->index(['workspace_id', 'contact_id']);
        });

        Schema::create('customer_subscription_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_subscription_id')->constrained()->cascadeOnDelete();
            $table->boolean('is_addon')->default(false);
            $table->unsignedSmallInteger('plan_position');                                 // its place among its plan version's lines, or add-ons, from 0
            $table->foreignId('item_id')->constrained('items');                            // an item a subscription bills is not deleted
            $table->string('description', 500)->nullable();
            $table->string('billing_model', 20);                                           // a plan line's, or one_time for an add-on
            $table->foreignId('usage_metric_id')->nullable()->constrained('customer_usage_metrics');
            $table->decimal('quantity', 15, 3)->default(1);
            $table->decimal('included_quantity', 15, 3)->nullable();
            $table->decimal('unit_price', 15, 2)->default(0);
            $table->json('tiers')->nullable();
            $table->boolean('discountable')->default(true);
            $table->decimal('amount', 15, 2)->nullable();                                  // each period (once, for one-time) at its quantity; none for metered usage
            $table->unsignedSmallInteger('position')->default(1);
            $table->timestamps();
        });

        // After Plans, in a menu that exists: a fresh install gets it from AppCatalogSeeder.
        $plans = DB::table('menu_items')->where('family_key', 'subscriptions')->where('route', '/subscriptions/plans')->value('sort_order');

        if ($plans !== null && ! DB::table('menu_items')->where('family_key', 'subscriptions')->where('route', '/subscriptions')->exists()) {
            DB::table('menu_items')->insert([
                'section' => 'apps', 'family_key' => 'subscriptions', 'label' => 'Subscriptions', 'icon' => 'repeat', 'route' => '/subscriptions', 'min_edition' => 'lite',
                'permission_key' => 'subscriptions.subscriptions.view', 'sort_order' => $plans + 2, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        CatalogVersion::bump();
    }

    public function down(): void
    {
        DB::table('menu_items')->where('family_key', 'subscriptions')->where('route', '/subscriptions')->delete();

        CatalogVersion::bump();

        Schema::dropIfExists('customer_subscription_lines');
        Schema::dropIfExists('customer_subscriptions');

        Schema::table('customer_subscription_settings', function (Blueprint $table) {
            $table->dropColumn('default_invoice_method');
        });
    }
};
