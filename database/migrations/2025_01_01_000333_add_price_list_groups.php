<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Price lists for customer groups (Doc 21 Phase K1; sections 16.19 and
 * 19.13): the groups a price list is for, beside the customers it names.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('price_list_groups', function (Blueprint $table) {
            $table->foreignId('price_list_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_group_id')->constrained()->cascadeOnDelete();

            $table->primary(['price_list_id', 'customer_group_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('price_list_groups');
    }
};
