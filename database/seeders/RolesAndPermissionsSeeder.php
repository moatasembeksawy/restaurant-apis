<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\Tenant\Navigation\PageCatalog;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolesAndPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        setPermissionsTeamId(null);

        $permissions = [
            // Tables
            'tables.view', 'tables.create', 'tables.update', 'tables.delete',

            // Menu
            'menu.view', 'menu.create', 'menu.update', 'menu.delete',

            // Orders
            'orders.view', 'orders.create', 'orders.update', 'orders.cancel',

            // Kitchen
            'kitchen.view', 'kitchen.update',

            // Printing
            'printing.view', 'printing.manage', 'printing.execute',

            // Payments
            'payments.process', 'payments.discount', 'payments.refund',

            // Reports
            'reports.view', 'reports.export',

            // Business days
            'business_days.view', 'business_days.manage',

            // Offers
            'offers.view', 'offers.manage',

            // Audit
            'audit.view',

            // Inventory (Phase 3)
            'inventory.view', 'inventory.manage', 'suppliers.manage',

            // Staff (Phase 3)
            'staff.view', 'staff.manage',

            // Shifts and finance
            'shifts.view', 'shifts.operate',
            'cash_movements.view', 'cash_movements.create', 'cash_movements.reverse',
            'expenses.view', 'expenses.create', 'expenses.approve', 'expense_categories.manage',

            // Users
            'users.view', 'users.manage',

            // Branches
            'branches.view', 'branches.manage',

            // Subscription
            'subscription.view', 'subscription.manage', 'subscription.cancel',

            // Caller-ID devices
            'telephony.manage',

            // Frontend pages
            ...PageCatalog::permissionNames(),
        ];

        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        // ── Roles and their permissions ────────────────────────────────────────

        Role::firstOrCreate(['name' => 'owner', 'guard_name' => 'web'])
            ->syncPermissions(Permission::all());

        Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'web'])
            ->syncPermissions([
                'tables.view', 'tables.create', 'tables.update',
                'menu.view', 'menu.create', 'menu.update',
                'orders.view', 'orders.create', 'orders.update', 'orders.cancel',
                'kitchen.view', 'kitchen.update',
                'printing.view', 'printing.manage', 'printing.execute',
                'payments.process', 'payments.discount', 'payments.refund',
                'reports.view', 'reports.export',
                'business_days.view', 'business_days.manage',
                'audit.view',
                'offers.view', 'offers.manage',
                'inventory.view', 'inventory.manage',
                'staff.view', 'staff.manage',
                'shifts.view', 'shifts.operate',
                'cash_movements.view', 'cash_movements.create', 'cash_movements.reverse',
                'expenses.view', 'expenses.create', 'expenses.approve', 'expense_categories.manage',
                'users.view',
                'subscription.view', 'subscription.manage',
                'suppliers.manage',
                'telephony.manage',
            ]);

        Role::firstOrCreate(['name' => 'cashier', 'guard_name' => 'web'])
            ->syncPermissions([
                'tables.view',
                'menu.view',
                'orders.view', 'orders.create', 'orders.update',
                'payments.process', 'payments.discount',
                'reports.view',
                'business_days.view',
                'offers.view',
                'printing.view', 'printing.execute',
                'shifts.view', 'shifts.operate',
                'cash_movements.view', 'cash_movements.create',
                'expenses.view', 'expenses.create',
            ]);

        Role::firstOrCreate(['name' => 'waiter', 'guard_name' => 'web'])
            ->syncPermissions([
                'tables.view', 'tables.update',
                'menu.view',
                'orders.view', 'orders.create', 'orders.update',
                'printing.view', 'printing.execute',
                'offers.view',
                'shifts.view', 'shifts.operate',
            ]);

        Role::firstOrCreate(['name' => 'cook', 'guard_name' => 'web'])
            ->syncPermissions([
                'kitchen.view', 'kitchen.update',
                'orders.view',
                'printing.view', 'printing.execute',
                'shifts.view', 'shifts.operate',
            ]);

        Role::firstOrCreate(['name' => 'rider', 'guard_name' => 'web'])
            ->syncPermissions([]);

        Role::firstOrCreate(['name' => 'storekeeper', 'guard_name' => 'web'])
            ->syncPermissions([
                'inventory.view', 'inventory.manage',
                'suppliers.manage',
                'branches.view',
                'shifts.view', 'shifts.operate',
            ]);

        $this->grantPagePermissions();

        $this->command->info('Roles and permissions seeded.');
    }

    private function grantPagePermissions(): void
    {
        $grants = PageCatalog::defaultGrants();

        Role::query()
            ->where('guard_name', 'web')
            ->with('permissions')
            ->each(function (Role $role) use ($grants): void {
                $held = $role->permissions->pluck('name')->all();
                $pages = array_keys(array_filter(
                    $grants,
                    fn (string $source): bool => in_array($source, $held, true),
                ));

                if ($pages !== []) {
                    $role->givePermissionTo($pages);
                }
            });
    }
}
