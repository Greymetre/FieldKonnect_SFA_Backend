<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Roles created from Settings > Roles were saved with the "web" guard, while
 * users (User::$guard_name) and every permission use "users". Move them over
 * so they show on the Roles & Permissions screen and can be assigned normally.
 * A "web" role is skipped if a "users" role with the same name already exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        $taken = DB::table('roles')->where('guard_name', 'users')->pluck('name')->map(fn ($name) => strtolower($name))->all();
        DB::table('roles')->where('guard_name', '!=', 'users')->get(['id', 'name'])
            ->reject(fn ($role) => in_array(strtolower($role->name), $taken, true))
            ->each(fn ($role) => DB::table('roles')->where('id', $role->id)->update(['guard_name' => 'users', 'updated_at' => now()]));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // No way to know which roles were "web" before; nothing to undo.
    }
};
