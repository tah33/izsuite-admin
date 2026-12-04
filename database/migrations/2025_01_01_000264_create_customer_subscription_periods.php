<?php

use App\Services\User\Apps\CatalogVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 20 Phase C1: recurring invoices (sections 20.12 and 20.13).
 *
 * - customer_subscription_periods: each billing period of a subscription that
 *   has come to be invoiced - one row a period, unique by its subscription
 *   and number (its billing reference, SUB-00001/3), so the schedule run
 *   again never makes a second invoice for it - with the invoice made for it,
 *   whether it was made late (a missed period), how it went out, and why it
 *   failed, if it did.
 * - sales_document_lines.customer_subscription_period_id: the period an
 *   invoice line bills, and through it its subscription.
 * - customer_subscription_settings.missed_invoices: what a missed period's
 *   invoice is made as (the catch-up rule) - as its subscription says, or a
 *   draft for review.
 * - Subscriptions' menu gains Recurring Invoices, after Subscriptions (20.3).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_subscription_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_subscription_id')->constrained('customer_subscriptions'); // an invoiced subscription is never deleted
            $table->unsignedInteger('sequence');                 // n of CustomerSubscriptionSchedule, from 0; its reference shows n + 1
            $table->date('starts_on');
            $table->date('ends_on');
            $table->date('bill_on');                             // the day its schedule invoices it
            $table->string('status', 20);                        // invoiced | failed | nothing (nothing to bill: its lines billed by usage)
            $table->foreignId('sales_document_id')->nullable()->constrained('sales_documents')->nullOnDelete(); // none: its draft was deleted
            $table->date('invoiced_on')->nullable();             // the business's day its invoice was made
            $table->boolean('late')->default(false);             // made after its day: a missed period
            $table->string('sent_as', 20)->nullable();           // draft | issued | emailed
            $table->string('note', 500)->nullable();             // why it failed, or went out otherwise than its subscription says
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->foreignId('made_by')->nullable()->constrained('users')->nullOnDelete(); // none: the schedule
            $table->timestamps();

            $table->unique(['customer_subscription_id', 'sequence'], 'customer_subscription_periods_unique');
            $table->index(['workspace_id', 'bill_on']);
            $table->index(['workspace_id', 'status']);
        });

        Schema::table('sales_document_lines', function (Blueprint $table) {
            $table->foreignId('customer_subscription_period_id')->nullable()->after('deposit_invoice_id')
                ->constrained('customer_subscription_periods')->nullOnDelete();
        });

        Schema::table('customer_subscription_settings', function (Blueprint $table) {
            $table->string('missed_invoices', 10)->default('as_set')->after('default_invoice_method'); // as_set | draft
        });

        // After Subscriptions, in a menu that exists: a fresh install gets it from AppCatalogSeeder.
        $subscriptions = DB::table('menu_items')->where('family_key', 'subscriptions')->where('route', '/subscriptions')->value('sort_order');

        if ($subscriptions !== null && ! DB::table('menu_items')->where('family_key', 'subscriptions')->where('route', '/subscriptions/invoices')->exists()) {
            DB::table('menu_items')->insert([
                'section' => 'apps', 'family_key' => 'subscriptions', 'label' => 'Recurring Invoices', 'icon' => 'receipt', 'route' => '/subscriptions/invoices', 'min_edition' => 'lite',
                'permission_key' => 'subscriptions.subscriptions.view', 'sort_order' => $subscriptions + 2, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        CatalogVersion::bump();
    }

    public function down(): void
    {
        DB::table('menu_items')->where('family_key', 'subscriptions')->where('route', '/subscriptions/invoices')->delete();

        CatalogVersion::bump();

        Schema::table('customer_subscription_settings', function (Blueprint $table) {
            $table->dropColumn('missed_invoices');
        });

        Schema::table('sales_document_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('customer_subscription_period_id');
        });

        Schema::dropIfExists('customer_subscription_periods');
    }
};
