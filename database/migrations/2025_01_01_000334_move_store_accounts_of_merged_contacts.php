<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Doc 21 Phase K1: a merge takes a contact's online store account along from
 * now on (ContactMergeRepository::move()). Those of contacts merged before go
 * to the one kept too - through every merge since - so that its price lists,
 * customer groups and referral code are theirs at the store.
 */
return new class extends Migration
{
    public function up(): void
    {
        $accounts = DB::table('storefront_customers')
            ->whereIn('contact_id', DB::table('contacts')->whereNotNull('merged_into_id')->select('id'))
            ->orderBy('id')
            ->get(['id', 'contact_id']);

        foreach ($accounts as $account) {
            $kept = $account->contact_id;

            while ($into = DB::table('contacts')->where('id', $kept)->value('merged_into_id')) {
                $kept = $into;
            }

            DB::table('storefront_customers')->where('id', $account->id)->update(['contact_id' => $kept]);
        }
    }

    /** They stay with the contact kept: which one each had is not known. */
    public function down(): void {}
};
