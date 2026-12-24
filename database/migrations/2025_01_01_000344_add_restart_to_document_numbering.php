<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The period a document's number carries and how often numbers start again,
 * as two choices (Doc 11 section 21: "Year or Month Component", "Reset Rule").
 * A numbering made before restarts with the period it carries, as it did.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_numbering', function (Blueprint $table) {
            $table->string('restart', 20)->default('none')->after('period');
        });

        DB::table('document_numbering')->update(['restart' => DB::raw('period')]);
    }

    public function down(): void
    {
        Schema::table('document_numbering', function (Blueprint $table) {
            $table->dropColumn('restart');
        });
    }
};
