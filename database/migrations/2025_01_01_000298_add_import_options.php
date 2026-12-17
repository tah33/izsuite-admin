<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Doc 21 Phase B4a: the marketing contact import (21.9). An import keeps
 * the options chosen with its columns - the consent purpose and where the
 * list came from - and each checked row a preview of what adding it would
 * do: the contact it goes to, if it is one already, and each answer on its
 * consent, with why one would not be recorded.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('imports', function (Blueprint $table) {
            $table->json('options')->nullable()->after('mapping');
        });

        Schema::table('import_rows', function (Blueprint $table) {
            $table->json('preview')->nullable()->after('duplicates');
        });
    }

    public function down(): void
    {
        Schema::table('import_rows', function (Blueprint $table) {
            $table->dropColumn('preview');
        });

        Schema::table('imports', function (Blueprint $table) {
            $table->dropColumn('options');
        });
    }
};
