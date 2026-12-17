<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Doc 21 Phase B2b: dynamic audiences (21.8) - their contacts chosen by
 * rules on the contact's own data each time they are counted or listed.
 * An audience keeps its rules in filters; a static one has none.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audiences', function (Blueprint $table) {
            $table->json('filters')->nullable()->after('type');
        });
    }

    public function down(): void
    {
        // Without their rules dynamic audiences mean nothing: they go with them.
        DB::table('audiences')->where('type', 'dynamic')->delete();

        Schema::table('audiences', function (Blueprint $table) {
            $table->dropColumn('filters');
        });
    }
};
