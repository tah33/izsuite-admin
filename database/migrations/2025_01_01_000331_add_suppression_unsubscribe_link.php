<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 21 Phase J2 (21.35): the link an unsubscribe came through, kept with its
 * entry on the suppression list - so the Unsubscribe Report can say which
 * campaign, or which other e-mail, each one came from. The entries unsubscribes
 * made before get theirs: the link with their address first followed then.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_suppressions', function (Blueprint $table) {
            $table->foreignId('unsubscribe_link_id')->nullable()->after('added_by')->constrained('marketing_unsubscribe_links')->nullOnDelete();
        });

        DB::table('marketing_suppressions')->where('reason', 'unsubscribed')->whereNull('added_by')->whereNotNull('address')->orderBy('id')->chunkById(500, function ($entries) {
            foreach ($entries as $entry) {
                // The two were saved together, the link last.
                $link = DB::table('marketing_unsubscribe_links')
                    ->where('workspace_id', $entry->workspace_id)
                    ->where('channel', $entry->channel)
                    ->where('address', $entry->address)
                    ->whereBetween('used_at', [$entry->created_at, date('Y-m-d H:i:s', strtotime($entry->created_at) + 60)])
                    ->orderBy('used_at')
                    ->orderBy('id')
                    ->value('id');

                if ($link) {
                    DB::table('marketing_suppressions')->where('id', $entry->id)->update(['unsubscribe_link_id' => $link]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('marketing_suppressions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('unsubscribe_link_id');
        });
    }
};
