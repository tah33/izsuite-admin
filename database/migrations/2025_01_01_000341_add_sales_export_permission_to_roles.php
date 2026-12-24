<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Exporting sales data has a permission of its own (Doc 08 section 23, Doc 16
 * section 16.27). Every role keeps what it can do today: one that exports the
 * Documents page, where the sales documents it may view already are, is given
 * it - for the sales lists' new Export. The sidebars, which carry each user's
 * permissions, are built afresh.
 */
return new class extends Migration
{
    private const EXPORT = 'sales.data.export';

    /** The documents a role has to see one kind of, besides exporting documents and seeing their values. */
    private const VIEWS = ['sales.quotations.view', 'sales.proformas.view', 'sales.orders.view', 'sales.invoices.view', 'sales.credit_notes.view'];

    public function up(): void
    {
        DB::table('workspace_roles')->where('full_access', false)->orderBy('id')->each(function (object $role) {
            $held = json_decode($role->permissions ?? '[]', true) ?: [];

            if (array_diff(['documents.export', 'sales.values.view'], $held) || ! array_intersect(self::VIEWS, $held) || in_array(self::EXPORT, $held, true)) {
                return;
            }

            DB::table('workspace_roles')->where('id', $role->id)->update(['permissions' => json_encode([...$held, self::EXPORT])]);
        });

        DB::table('workspaces')->increment('nav_version');
    }

    public function down(): void
    {
        DB::table('workspace_roles')->orderBy('id')->each(function (object $role) {
            $held = json_decode($role->permissions ?? '[]', true) ?: [];

            if (in_array(self::EXPORT, $held, true)) {
                DB::table('workspace_roles')->where('id', $role->id)->update(['permissions' => json_encode(array_values(array_diff($held, [self::EXPORT])))]);
            }
        });

        DB::table('workspaces')->increment('nav_version');
    }
};
