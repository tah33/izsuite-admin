<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Doc 21 Phase H2i: the answers kept for a repeated request (Doc 14 section
 * 22 - Phase A) kept encrypted, as IdempotencyKey's cast now writes them - a
 * gift card's issue, and a Point of Sale sale selling one, answer with whole
 * codes. Those kept now - a day's at most - are encrypted in place; rolled
 * back, they are decrypted. Each way leaves alone a row already as it would
 * make it: one the new code kept before this ran is not encrypted twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('idempotency_keys')->whereNotNull('response')->eachById(function (object $row): void {
            if ($this->decrypted($row->response) === null) {
                DB::table('idempotency_keys')->where('id', $row->id)->update(['response' => Crypt::encryptString($row->response)]);
            }
        });
    }

    public function down(): void
    {
        DB::table('idempotency_keys')->whereNotNull('response')->eachById(function (object $row): void {
            $plain = $this->decrypted($row->response);

            if ($plain !== null) {
                DB::table('idempotency_keys')->where('id', $row->id)->update(['response' => $plain]);
            }
        });
    }

    /** The answer decrypted - or null, as it is kept plain. */
    private function decrypted(string $response): ?string
    {
        try {
            return Crypt::decryptString($response);
        } catch (DecryptException) {
            return null;
        }
    }
};
