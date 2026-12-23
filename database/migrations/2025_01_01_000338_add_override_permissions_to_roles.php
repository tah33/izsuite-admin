<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Recording an exact duplicate, changing a transaction's exchange rate and
 * changing a line's tax have permissions of their own (Doc 09 section 11, Doc
 * 10 section 11, Doc 11 sections 7 and 11). Every role keeps what it can do
 * today: one that records purchases or expenses is given the duplicate's, and
 * one that makes or changes sales, purchases or expenses the other two. The
 * sidebars, which carry each user's permissions, are built afresh.
 */
return new class extends Migration
{
    private const MAKES = [
        'sales.quotations.create', 'sales.quotations.edit', 'sales.proformas.create', 'sales.proformas.edit',
        'sales.orders.create', 'sales.orders.edit', 'sales.invoices.create', 'sales.invoices.edit',
        'purchases.purchases.create', 'purchases.purchases.edit', 'expenses.expenses.create', 'expenses.expenses.edit',
    ];

    /** Each new permission, and those that did what it covers until now. */
    private const GIVEN = [
        'purchases.purchases.duplicate' => ['purchases.purchases.record'],
        'expenses.expenses.duplicate'   => ['expenses.expenses.record'],
        'transactions.rate'             => self::MAKES,
        'transactions.tax'              => self::MAKES,
    ];

    public function up(): void
    {
        DB::table('workspace_roles')->where('full_access', false)->orderBy('id')->each(function (object $role) {
            $held  = json_decode($role->permissions ?? '[]', true) ?: [];
            $given = array_keys(array_filter(self::GIVEN, fn (array $did) => array_intersect($did, $held) !== []));
            $now   = array_values(array_unique([...$held, ...$given]));

            if ($now !== $held) {
                DB::table('workspace_roles')->where('id', $role->id)->update(['permissions' => json_encode($now)]);
            }
        });

        DB::table('workspaces')->increment('nav_version');
    }

    public function down(): void
    {
        DB::table('workspace_roles')->orderBy('id')->each(function (object $role) {
            $held = json_decode($role->permissions ?? '[]', true) ?: [];
            $kept = array_values(array_diff($held, array_keys(self::GIVEN)));

            if ($kept !== $held) {
                DB::table('workspace_roles')->where('id', $role->id)->update(['permissions' => json_encode($kept)]);
            }
        });

        DB::table('workspaces')->increment('nav_version');
    }
};
