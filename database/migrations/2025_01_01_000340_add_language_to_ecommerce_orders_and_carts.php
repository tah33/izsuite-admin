<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 19 section 19.4: the language a customer read the store in as they
 * ordered, or last used their cart, so that their e-mails are in it. Those
 * made before are written to in the store's default language, as they were.
 */
return new class extends Migration
{
    private const TABLES = ['ecommerce_orders', 'ecommerce_carts'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->string('language', 10)->nullable()->after('currency');
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->dropColumn('language');
            });
        }
    }
};
