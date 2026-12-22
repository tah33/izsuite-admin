<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 21 Phase K2: the online store for customer groups (Doc 19 sections
 * 19.8 and 19.11). A listing may be shown to the customer groups chosen
 * alone - visibility "groups" - and a collection may be made for some - kind
 * "customer_group": here, the groups of each.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_product_groups', function (Blueprint $table) {
            $table->foreignId('catalog_product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_group_id')->constrained()->cascadeOnDelete();
            $table->primary(['catalog_product_id', 'customer_group_id']);
        });

        Schema::create('catalog_collection_groups', function (Blueprint $table) {
            $table->foreignId('catalog_collection_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_group_id')->constrained()->cascadeOnDelete();
            $table->primary(['catalog_collection_id', 'customer_group_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_collection_groups');
        Schema::dropIfExists('catalog_product_groups');
    }
};
