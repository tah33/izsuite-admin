<?php

use App\Support\Permissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Doc 12 section 11: an app can bring a role of its own - Point of Sale its
 * Cashier - added as the app is turned on. The businesses that have such an
 * app on already get its role here, held by nobody; one that has a role of
 * the same name keeps its own instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now    = now();
        $active = DB::table('workspace_apps')->where('status', 'active')->get(['workspace_id', 'family_key'])->groupBy('workspace_id');

        foreach ($active as $workspaceId => $apps) {
            $families = $apps->pluck('family_key')->all();
            $roles    = DB::table('workspace_roles')->where('workspace_id', $workspaceId)->get(['name', 'template']);

            // Not set up yet: it gets every default role at once, these among them.
            if ($roles->isEmpty()) {
                continue;
            }

            foreach (Permissions::appTemplates($families) as $template) {
                $role = Permissions::roleFrom($template, $families);

                if ($roles->contains('template', $template) || $roles->contains(fn (object $held) => mb_strtolower($held->name) === mb_strtolower($role['name']))) {
                    continue;
                }

                DB::table('workspace_roles')->insert([
                    'workspace_id' => $workspaceId, 'template' => $template, ...$role, 'permissions' => json_encode($role['permissions']),
                    'is_active'    => true, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('workspace_roles')
            ->whereIn('template', array_keys(Permissions::APP_TEMPLATES))
            ->whereNotIn('id', DB::table('workspace_members')->select('role_id'))
            ->delete();
    }
};
