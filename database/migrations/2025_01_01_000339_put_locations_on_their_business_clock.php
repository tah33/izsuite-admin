<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A register now prints its receipts and reports by its location's time zone
 * (Doc 12 section 17), which nothing used before. A business's first location
 * started on UTC and stayed there when the business chose its own time zone:
 * each one still on UTC is put on its business's, so its receipts keep
 * showing the time they show today. Not undone: which ones moved is not kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('business_settings')->whereNotNull('workspace_id')->where('timezone', '!=', 'UTC')->orderBy('id')->each(function (object $settings) {
            DB::table('locations')->where('workspace_id', $settings->workspace_id)
                ->where(fn ($query) => $query->whereNull('timezone')->orWhere('timezone', 'UTC'))
                ->update(['timezone' => $settings->timezone]);
        });
    }

    public function down(): void
    {
        // Nothing to undo.
    }
};
