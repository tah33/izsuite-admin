<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 21 Phase J5b (21.38): two contacts merged that were both members of a
 * loyalty programme. The merged one's membership is closed, its points moved
 * by an entry in each ledger, and names the one it was merged into: a sale
 * that gave it points still moves them - paid, credited or voided - there.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loyalty_memberships', function (Blueprint $table) {
            $table->foreignId('merged_into_id')->nullable()->after('closed_at')->constrained('loyalty_memberships')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('loyalty_memberships', function (Blueprint $table) {
            $table->dropConstrainedForeignId('merged_into_id');
        });
    }
};
