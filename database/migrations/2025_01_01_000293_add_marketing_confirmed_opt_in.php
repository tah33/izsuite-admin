<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Doc 21 Phase A2c: confirmed opt-in. Settings' Marketing Contact rules gain
 * whether consent to marketing by e-mail given online waits for the
 * customer to confirm it; a consent waiting has the status pending, the hash
 * of its link's token, when it was asked for - and, once confirmed, when.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_settings', function (Blueprint $table) {
            $table->boolean('confirm_opt_in')->default(false)->after('default_language');
        });

        Schema::table('marketing_consents', function (Blueprint $table) {
            $table->string('confirm_token_hash', 64)->nullable()->unique()->after('withdrawal_note');
            $table->timestamp('confirm_sent_at')->nullable()->after('confirm_token_hash');
            $table->timestamp('confirmed_at')->nullable()->after('confirm_sent_at');
        });
    }

    public function down(): void
    {
        // The code before knows no pending consent: one never confirmed is no consent, so withdrawn - saying why.
        DB::table('marketing_consents')->where('status', 'pending')->update([
            'status'          => 'withdrawn',
            'withdrawn_at'    => now(),
            'withdrawal_note' => 'Never confirmed: confirmed opt-in was taken out of izSuite.',
        ]);

        Schema::table('marketing_consents', function (Blueprint $table) {
            $table->dropUnique(['confirm_token_hash']);
            $table->dropColumn(['confirm_token_hash', 'confirm_sent_at', 'confirmed_at']);
        });

        Schema::table('marketing_settings', function (Blueprint $table) {
            $table->dropColumn('confirm_opt_in');
        });
    }
};
