<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Archiving and restoring a payment account has a permission of its own
 * (Doc 05 section 18), where Edit used to cover it. A role that could do it
 * until now is given it. The sidebars, which carry each user's permissions,
 * are built afresh.
 */
return new class extends Migration
{
    private const ACTIVATE = 'payment_accounts.activate';

    public function up(): void
    {
        DB::table('workspace_roles')->where('full_access', false)->orderBy('id')->each(function (object $role) {
            $held = json_decode($role->permissions ?? '[]', true) ?: [];

            if (! in_array('payment_accounts.edit', $held, true) || in_array(self::ACTIVATE, $held, true)) {
                return;
            }

            DB::table('workspace_roles')->where('id', $role->id)->update(['permissions' => json_encode([...$held, self::ACTIVATE])]);
        });

        DB::table('workspaces')->increment('nav_version');
    }

    public function down(): void
    {
        DB::table('workspace_roles')->orderBy('id')->each(function (object $role) {
            $held = json_decode($role->permissions ?? '[]', true) ?: [];

            if (in_array(self::ACTIVATE, $held, true)) {
                DB::table('workspace_roles')->where('id', $role->id)->update(['permissions' => json_encode(array_values(array_diff($held, [self::ACTIVATE])))]);
            }
        });

        DB::table('workspaces')->increment('nav_version');
    }
};
