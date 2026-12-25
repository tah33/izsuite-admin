<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Payment accounts and transfers at their locations (Doc 12 section 21):
 *
 * - payment_account_locations: the locations a payment account belongs to -
 *   none for the whole business. It takes the place of
 *   payment_accounts.location_id, which held one at most.
 * - account_transfers.location_id: the location a transfer was made at, as
 *   every transaction has one. A transfer made before this keeps none.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_account_locations', function (Blueprint $table) {
            $table->foreignId('payment_account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();

            $table->primary(['payment_account_id', 'location_id']);
        });

        DB::table('payment_account_locations')->insertUsing(
            ['payment_account_id', 'location_id'],
            DB::table('payment_accounts')->whereNotNull('location_id')->select('id', 'location_id'),
        );

        Schema::table('payment_accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('location_id');
        });

        Schema::table('account_transfers', function (Blueprint $table) {
            $table->foreignId('location_id')->nullable()->after('to_account_id')->constrained()->nullOnDelete();
        });
    }

    /** One location an account again: the first of those it had. */
    public function down(): void
    {
        Schema::table('account_transfers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('location_id');
        });

        Schema::table('payment_accounts', function (Blueprint $table) {
            $table->foreignId('location_id')->nullable()->after('currency')->constrained()->nullOnDelete();
        });

        DB::table('payment_account_locations')
            ->selectRaw('payment_account_id, MIN(location_id) as location_id')
            ->groupBy('payment_account_id')
            ->orderBy('payment_account_id')
            ->each(fn (object $row) => DB::table('payment_accounts')->where('id', $row->payment_account_id)->update(['location_id' => $row->location_id]));

        Schema::dropIfExists('payment_account_locations');
    }
};
