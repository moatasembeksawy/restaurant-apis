<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        setPermissionsTeamId(null);

        $manage = Permission::firstOrCreate(['name' => 'telephony.manage', 'guard_name' => 'web']);

        // Includes tenant-customized copies of these roles, which predate this permission.
        Role::query()
            ->where('guard_name', 'web')
            ->whereIn('name', ['owner', 'manager'])
            ->with('permissions')
            ->get()
            ->each(fn (Role $role) => $role->givePermissionTo($manage));

        $this->forgetPermissionCache();
    }

    public function down(): void
    {
        setPermissionsTeamId(null);

        Permission::query()
            ->where('guard_name', 'web')
            ->where('name', 'telephony.manage')
            ->delete();

        $this->forgetPermissionCache();
    }

    private function forgetPermissionCache(): void
    {
        try {
            app()[PermissionRegistrar::class]->forgetCachedPermissions();
        } catch (Throwable) {
            // Cache backend unavailable (typical: Redis not started).
        }
    }
};
