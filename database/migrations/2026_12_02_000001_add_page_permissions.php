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

        foreach (array_keys($this->grants()) as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        $this->forgetPermissionCache();

        Role::query()
            ->where('guard_name', 'web')
            ->with('permissions')
            ->each(function (Role $role): void {
                $held = $role->permissions->pluck('name')->all();
                $pages = $role->name === 'owner'
                    ? array_keys($this->grants())
                    : array_keys(array_filter(
                        $this->grants(),
                        fn (string $source): bool => in_array($source, $held, true),
                    ));

                if ($pages !== []) {
                    $role->givePermissionTo($pages);
                }
            });

        $this->forgetPermissionCache();
    }

    public function down(): void
    {
        setPermissionsTeamId(null);

        Permission::query()
            ->where('guard_name', 'web')
            ->whereIn('name', array_keys($this->grants()))
            ->delete();

        $this->forgetPermissionCache();
    }

    /**
     * Page permission => existing permission whose holders get it.
     *
     * @return array<string, string>
     */
    private function grants(): array
    {
        return [
            'pages.cashier_pos' => 'orders.create',
            'pages.cashier_dashboard' => 'reports.view',
            'pages.daily_orders' => 'orders.view',
            'pages.kitchen' => 'kitchen.view',
            'pages.tables' => 'tables.view',
            'pages.delivery_orders' => 'orders.view',
            'pages.rider_orders' => 'orders.view',
            'pages.riders' => 'staff.view',
            'pages.districts' => 'branches.manage',
            'pages.menu_categories' => 'menu.view',
            'pages.menu_items' => 'menu.view',
            'pages.menu_packages' => 'menu.view',
            'pages.offers' => 'offers.view',
            'pages.ingredients' => 'inventory.view',
            'pages.stock_movements' => 'inventory.view',
            'pages.stock_counts' => 'inventory.view',
            'pages.stock_transfers' => 'inventory.manage',
            'pages.suppliers' => 'suppliers.manage',
            'pages.purchase_orders' => 'inventory.manage',
            'pages.customers' => 'users.view',
            'pages.business_days' => 'business_days.view',
            'pages.staff_shifts' => 'shifts.view',
            'pages.current_shift_report' => 'shifts.view',
            'pages.expenses' => 'expenses.view',
            'pages.expense_summary' => 'expenses.view',
            'pages.expense_categories' => 'expense_categories.manage',
            'pages.item_cost' => 'expenses.view',
            'pages.reports' => 'reports.view',
            'pages.advanced_reports' => 'reports.view',
            'pages.intelligence' => 'reports.view',
            'pages.branches' => 'branches.view',
            'pages.staff' => 'staff.view',
            'pages.roles' => 'users.manage',
            'pages.printers' => 'printing.view',
            'pages.audit_log' => 'audit.view',
        ];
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
