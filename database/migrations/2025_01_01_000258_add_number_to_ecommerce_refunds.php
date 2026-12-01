<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 19 Phase J2c - an online order's refund receipt (section 19.39): each
 * refund that paid something back is numbered, RF-00001 on in each business,
 * by a sequence of its own - those made before it numbered now, oldest
 * first, and the sequence left to follow them. A refund kept whole as the
 * customer's credit paid nothing back: it has no receipt, and no number.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ecommerce_refunds', function (Blueprint $table) {
            $table->string('number', 30)->nullable()->after('ecommerce_return_id');
            $table->unique(['workspace_id', 'number']);
        });

        $now = now();

        foreach (DB::table('ecommerce_refunds')->where('refunded', '>', 0)->orderBy('id')->get(['id', 'workspace_id'])->groupBy('workspace_id') as $workspaceId => $refunds) {
            foreach ($refunds->values() as $index => $refund) {
                DB::table('ecommerce_refunds')->where('id', $refund->id)->update(['number' => sprintf('RF-%05d', $index + 1)]);
            }

            DB::table('workspace_sequences')->insert(['workspace_id' => $workspaceId, 'name' => 'ecommerce_refund', 'last_value' => $refunds->count(), 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        DB::table('workspace_sequences')->where('name', 'ecommerce_refund')->delete();

        Schema::table('ecommerce_refunds', function (Blueprint $table) {
            $table->dropUnique(['workspace_id', 'number']);
            $table->dropColumn('number');
        });
    }
};
