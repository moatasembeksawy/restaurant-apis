<?php

declare(strict_types=1);

use App\Modules\Tenant\Models\Tenant;
use Illuminate\Database\Eloquent\Model;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

it('grants telephony.manage to existing and customized roles', function (): void {
    Model::preventLazyLoading();
    setPermissionsTeamId(null);
    Permission::query()->where('name', 'telephony.manage')->delete();

    $tenant = Tenant::factory()->create();
    $override = Role::query()->create(['name' => 'manager', 'guard_name' => 'web', 'tenant_id' => $tenant->id]);

    (require base_path('database/migrations/2026_12_19_000002_add_telephony_permissions.php'))->up();

    $roles = Role::query()->whereIn('name', ['owner', 'manager'])->with('permissions')->get();

    expect($roles)->toHaveCount(3)
        ->and($roles->every(fn (Role $r) => $r->permissions->contains('name', 'telephony.manage')))->toBeTrue()
        ->and($roles->contains('id', $override->id))->toBeTrue();
});
