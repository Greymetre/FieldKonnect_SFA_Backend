<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Follow-up chains on lead tasks.
 *
 *  - root_task_id: the first task of the chain (null on the first task itself).
 *  - follow_up_no: 0 for the first task, 1, 2, 3 ... for each follow-up.
 *  - follow_ups_stopped_at / _by: set on the first task when someone with
 *    "lead_task_close" closes the chain, so no more follow-ups are created.
 *  - Permission "lead_task_close", given to superadmin.
 */
return new class extends Migration
{
    private const GUARD = 'users';
    private const PERMISSION = 'lead_task_close';

    public function up(): void
    {
        Schema::table('lead_tasks', function (Blueprint $table) {
            if (! Schema::hasColumn('lead_tasks', 'root_task_id')) {
                $table->unsignedBigInteger('root_task_id')->nullable()->index()->after('parent_task_id');
            }
            if (! Schema::hasColumn('lead_tasks', 'follow_up_no')) {
                $table->unsignedSmallInteger('follow_up_no')->default(0)->after('root_task_id');
            }
            if (! Schema::hasColumn('lead_tasks', 'follow_ups_stopped_at')) {
                $table->timestamp('follow_ups_stopped_at')->nullable()->after('follow_up_no');
            }
            if (! Schema::hasColumn('lead_tasks', 'follow_ups_stopped_by')) {
                $table->unsignedBigInteger('follow_ups_stopped_by')->nullable()->after('follow_ups_stopped_at');
            }
        });

        // Follow-ups created before this: walk up parent_task_id to the first task.
        $parents = DB::table('lead_tasks')->whereNotNull('parent_task_id')->pluck('parent_task_id', 'id');
        foreach ($parents as $id => $parentId) {
            $root = $parentId;
            $level = 1;
            while (isset($parents[$root]) && $level < 100) {
                $root = $parents[$root];
                $level++;
            }
            DB::table('lead_tasks')->where('id', $id)->update(['root_task_id' => $root, 'follow_up_no' => $level]);
        }

        $permissionId = DB::table('permissions')->where('name', self::PERMISSION)->where('guard_name', self::GUARD)->value('id')
            ?: DB::table('permissions')->insertGetId([
                'name' => self::PERMISSION,
                'guard_name' => self::GUARD,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        $roleIds = DB::table('roles')->where('guard_name', self::GUARD)->whereRaw('LOWER(name) = ?', ['superadmin'])->pluck('id');
        foreach ($roleIds as $roleId) {
            DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $permissionId, 'role_id' => $roleId]);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $permissionId = DB::table('permissions')->where('name', self::PERMISSION)->where('guard_name', self::GUARD)->value('id');
        if ($permissionId) {
            DB::table('role_has_permissions')->where('permission_id', $permissionId)->delete();
            DB::table('model_has_permissions')->where('permission_id', $permissionId)->delete();
            DB::table('permissions')->where('id', $permissionId)->delete();
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Schema::table('lead_tasks', function (Blueprint $table) {
            foreach (['follow_ups_stopped_by', 'follow_ups_stopped_at', 'follow_up_no'] as $column) {
                if (Schema::hasColumn('lead_tasks', $column)) {
                    $table->dropColumn($column);
                }
            }
            if (Schema::hasColumn('lead_tasks', 'root_task_id')) {
                $table->dropIndex(['root_task_id']);
                $table->dropColumn('root_task_id');
            }
        });
    }
};
