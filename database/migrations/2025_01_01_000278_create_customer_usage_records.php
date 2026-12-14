<?php

use App\Services\User\Apps\CatalogVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 20 Phase F1: usage records (section 20.23).
 *
 * - customer_usage_records: a subscription's usage of one of the metrics it
 *   meters, for a day - numbered by its subscription (its usage 1, 2…), with
 *   the business's own reference and a note where given. Pending until
 *   someone who may approve usage approves it or rejects it - approved at
 *   once when they record it - and reversed once approved. Kept as it was
 *   recorded: never changed, nor deleted.
 * - Subscriptions' menu gains Usage, after Recurring Invoices (20.3).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_usage_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_subscription_id')->constrained('customer_subscriptions'); // recorded once it is active: never deleted
            $table->unsignedInteger('number');                                                   // its subscription's usage 1, 2…
            $table->foreignId('usage_metric_id')->constrained('customer_usage_metrics');         // a metric with usage is never deleted
            $table->date('used_on');                                                             // the business's day it was used
            $table->decimal('quantity', 15, 3);
            $table->string('reference', 100)->nullable();                                        // the business's own: once a metric of a subscription, while it counts
            $table->string('note', 500)->nullable();
            $table->string('status', 20);                                                        // pending | approved | rejected | reversed
            $table->string('reason', 500)->nullable();                                           // why it was rejected or reversed
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();    // who rejected or reversed it
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->unique(['customer_subscription_id', 'number'], 'customer_usage_records_number_unique');
            $table->index(['customer_subscription_id', 'used_on'], 'customer_usage_records_day_index');
            $table->index(['customer_subscription_id', 'usage_metric_id', 'reference'], 'customer_usage_records_reference_index');
            $table->index(['workspace_id', 'status', 'used_on'], 'customer_usage_records_status_index');
        });

        // After Recurring Invoices, in a menu that exists: a fresh install gets it from AppCatalogSeeder.
        $invoices = DB::table('menu_items')->where('family_key', 'subscriptions')->where('route', '/subscriptions/invoices')->value('sort_order');

        if ($invoices !== null && ! DB::table('menu_items')->where('family_key', 'subscriptions')->where('route', '/subscriptions/usage')->exists()) {
            DB::table('menu_items')->insert([
                'section' => 'apps', 'family_key' => 'subscriptions', 'label' => 'Usage', 'icon' => 'gauge', 'route' => '/subscriptions/usage', 'min_edition' => 'lite',
                'permission_key' => 'subscriptions.subscriptions.view', 'sort_order' => $invoices + 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        CatalogVersion::bump();
    }

    public function down(): void
    {
        DB::table('menu_items')->where('family_key', 'subscriptions')->where('route', '/subscriptions/usage')->delete();

        CatalogVersion::bump();

        Schema::dropIfExists('customer_usage_records');
    }
};
