<?php

declare(strict_types=1);

namespace App\Modules\Tenant\Navigation;

use App\Models\User;
use App\Shared\Support\Authorization\PermissionLabels;

/**
 * Frontend pages and the page permission required to show each one.
 */
class PageCatalog
{
    public const PREFIX = 'pages.';

    /**
     * Page key => existing permission whose holders get the page by default.
     *
     * @var array<string, string>
     */
    private const DEFAULT_GRANTS = [
        'cashier_pos' => 'orders.create',
        'cashier_dashboard' => 'reports.view',
        'daily_orders' => 'orders.view',
        'kitchen' => 'kitchen.view',
        'tables' => 'tables.view',
        'delivery_orders' => 'orders.view',
        'rider_orders' => 'orders.view',
        'riders' => 'staff.view',
        'districts' => 'branches.manage',
        'menu_categories' => 'menu.view',
        'menu_items' => 'menu.view',
        'menu_packages' => 'menu.view',
        'offers' => 'offers.view',
        'ingredients' => 'inventory.view',
        'stock_movements' => 'inventory.view',
        'stock_counts' => 'inventory.view',
        'stock_transfers' => 'inventory.manage',
        'suppliers' => 'suppliers.manage',
        'purchase_orders' => 'inventory.manage',
        'customers' => 'users.view',
        'business_days' => 'business_days.view',
        'staff_shifts' => 'shifts.view',
        'current_shift_report' => 'shifts.view',
        'expenses' => 'expenses.view',
        'expense_summary' => 'expenses.view',
        'expense_categories' => 'expense_categories.manage',
        'item_cost' => 'expenses.view',
        'reports' => 'reports.view',
        'advanced_reports' => 'reports.view',
        'intelligence' => 'reports.view',
        'branches' => 'branches.view',
        'staff' => 'staff.view',
        'roles' => 'users.manage',
        'printers' => 'printing.view',
        'audit_log' => 'audit.view',
    ];

    /** @return list<string> */
    public static function permissionNames(): array
    {
        return array_map(
            fn (string $key): string => self::PREFIX.$key,
            array_keys(self::DEFAULT_GRANTS),
        );
    }

    /**
     * Page permission => existing permission whose holders get it by default.
     *
     * @return array<string, string>
     */
    public static function defaultGrants(): array
    {
        $grants = [];

        foreach (self::DEFAULT_GRANTS as $key => $source) {
            $grants[self::PREFIX.$key] = $source;
        }

        return $grants;
    }

    /**
     * @return list<array{key: string, name: string, names: array{ar: string, en: string}, visible: bool, pages: list<array{key: string, name: string, names: array{ar: string, en: string}, path: string, permission: string, api_permission: string, visible: bool}>}>
     */
    public function forUser(User $user): array
    {
        $granted = array_flip($user->permissionNames());
        $locale = app()->getLocale() === 'ar' ? 'ar' : 'en';

        return array_map(function (array $group) use ($granted, $locale): array {
            $pages = array_map(function (array $page) use ($granted, $locale): array {
                $names = PermissionLabels::name($page['permission']);

                return [
                    'key' => $page['key'],
                    'name' => $names[$locale],
                    'names' => $names,
                    'path' => $page['path'],
                    'permission' => $page['permission'],
                    'api_permission' => $page['api_permission'],
                    'visible' => isset($granted[$page['permission']]),
                ];
            }, $group['pages']);

            $names = PermissionLabels::pageGroupName($group['key']);

            return [
                'key' => $group['key'],
                'name' => $names[$locale],
                'names' => $names,
                'visible' => $this->anyVisible($pages),
                'pages' => $pages,
            ];
        }, $this->groups());
    }

    /**
     * @return list<array{key: string, pages: list<array{key: string, path: string, permission: string, api_permission: string}>}>
     */
    private function groups(): array
    {
        return [
            [
                'key' => 'pos_orders',
                'pages' => [
                    $this->page('cashier_pos', '/cashier-pos'),
                    $this->page('cashier_dashboard', '/cashier-dashboard'),
                    $this->page('daily_orders', '/daily-operations/orders'),
                    $this->page('kitchen', '/daily-operations/kitchen'),
                    $this->page('tables', '/Tables'),
                ],
            ],
            [
                'key' => 'delivery',
                'pages' => [
                    $this->page('delivery_orders', '/riders-delivery'),
                    $this->page('rider_orders', '/riders-delivery-orders'),
                    $this->page('riders', '/riders'),
                    $this->page('districts', '/districts'),
                ],
            ],
            [
                'key' => 'menu',
                'pages' => [
                    $this->page('menu_categories', '/MenuCategories'),
                    $this->page('menu_items', '/MenuItems'),
                    $this->page('menu_packages', '/MenuPackages'),
                    $this->page('offers', '/offers'),
                ],
            ],
            [
                'key' => 'inventory',
                'pages' => [
                    $this->page('ingredients', '/ingredients'),
                    $this->page('stock_movements', '/stock-movements'),
                    $this->page('stock_counts', '/stock-counts'),
                    $this->page('stock_transfers', '/stock-transfers'),
                    $this->page('suppliers', '/suppliers'),
                    $this->page('purchase_orders', '/purchase-orders'),
                ],
            ],
            [
                'key' => 'customers',
                'pages' => [
                    $this->page('customers', '/customers'),
                ],
            ],
            [
                'key' => 'finance',
                'pages' => [
                    $this->page('business_days', '/business-days'),
                    $this->page('staff_shifts', '/staff-shifts'),
                    $this->page('current_shift_report', '/staff-shifts/current-report'),
                    $this->page('expenses', '/expenses'),
                    $this->page('expense_summary', '/expenses/summary'),
                    $this->page('expense_categories', '/expense-categories'),
                    $this->page('item_cost', '/expenses/item-cost'),
                ],
            ],
            [
                'key' => 'reports',
                'pages' => [
                    $this->page('reports', '/Reports'),
                    $this->page('advanced_reports', '/advanced-reports'),
                    $this->page('intelligence', '/Intelligence'),
                ],
            ],
            [
                'key' => 'settings',
                'pages' => [
                    $this->page('branches', '/branches'),
                    $this->page('staff', '/staff'),
                    $this->page('roles', '/roles'),
                    $this->page('printers', '/printer-routing'),
                    $this->page('audit_log', '/audit-log'),
                ],
            ],
        ];
    }

    /**
     * @param  list<array{visible: bool}>  $pages
     */
    private function anyVisible(array $pages): bool
    {
        foreach ($pages as $page) {
            if ($page['visible']) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{key: string, path: string, permission: string, api_permission: string}
     */
    private function page(string $key, string $path): array
    {
        return [
            'key' => $key,
            'path' => $path,
            'permission' => self::PREFIX.$key,
            'api_permission' => self::DEFAULT_GRANTS[$key],
        ];
    }
}
