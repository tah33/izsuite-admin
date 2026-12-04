<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 20 Phase A2: a plan's other billing models and its add-ons (sections
 * 20.7 and 20.8).
 *
 * Settings → Customer Subscriptions keeps the business's usage metrics
 * (20.33): what is measured for metered lines - API calls, storage - each with
 * a code unique in the business, a name and its unit.
 *
 * A plan line may now be priced by graduated or volume tiers (kept on the
 * line, in order: each up to a quantity, the last for everything above, with
 * its price per unit and a flat fee), or metered: a usage metric, the usage a
 * period includes, and a price per unit over it. Each line says whether a
 * subscription's discount applies to it. An add-on is a line of its own kind:
 * an extra a customer may take - recurring, one-time, by quantity or by usage.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_usage_metrics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('code', 40);
            $table->string('name', 100);
            $table->string('unit', 30);                                                    // what one of it is called: call, GB, hour
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['workspace_id', 'code']);
        });

        Schema::table('customer_plan_lines', function (Blueprint $table) {
            $table->boolean('is_addon')->default(false)->after('customer_plan_id');        // an extra a customer may take
            $table->foreignId('usage_metric_id')->nullable()->after('billing_model')->constrained('customer_usage_metrics'); // metered: a metric on a plan is not deleted
            $table->decimal('included_quantity', 15, 3)->nullable()->after('quantity');    // metered: the usage each period includes
            $table->json('tiers')->nullable()->after('unit_price');                        // graduated or volume: [{up_to, unit_price, flat_fee}], the last up to none
            $table->boolean('discountable')->default(true)->after('tiers');                // whether a subscription's discount applies to it
        });
    }

    public function down(): void
    {
        Schema::table('customer_plan_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('usage_metric_id');
            $table->dropColumn(['is_addon', 'included_quantity', 'tiers', 'discountable']);
        });

        Schema::dropIfExists('customer_usage_metrics');
    }
};
