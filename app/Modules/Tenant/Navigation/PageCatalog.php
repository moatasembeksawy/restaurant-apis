<?php

declare(strict_types=1);

namespace App\Modules\Tenant\Navigation;

use App\Models\User;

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
     * @return list<array{key: string, name: string, visible: bool, pages: list<array{key: string, name: string, path: string, permission: string, api_permission: string, visible: bool}>}>
     */
    public function forUser(User $user): array
    {
        $granted = array_flip($user->permissionNames());

        return array_map(function (array $group) use ($granted): array {
            $pages = array_map(function (array $page) use ($granted): array {
                $page['visible'] = isset($granted[$page['permission']]);

                return $page;
            }, $group['pages']);

            $group['pages'] = $pages;
            $group['visible'] = $this->anyVisible($pages);

            return $group;
        }, $this->groups());
    }

    /**
     * @return list<array{key: string, name: string, pages: list<array{key: string, name: string, path: string, permission: string, api_permission: string}>}>
     */
    private function groups(): array
    {
        return [
            [
                'key' => 'pos_orders',
                'name' => 'نقاط البيع والطلبات',
                'pages' => [
                    $this->page('cashier_pos', 'شاشة الكاشير', '/cashier-pos'),
                    $this->page('cashier_dashboard', 'لوحة الكاشير', '/cashier-dashboard'),
                    $this->page('daily_orders', 'طلبات اليوم', '/daily-operations/orders'),
                    $this->page('kitchen', 'شاشة المطبخ', '/daily-operations/kitchen'),
                    $this->page('tables', 'الطاولات', '/Tables'),
                ],
            ],
            [
                'key' => 'delivery',
                'name' => 'إدارة التوصيل',
                'pages' => [
                    $this->page('delivery_orders', 'طلبات التوصيل', '/riders-delivery'),
                    $this->page('rider_orders', 'طلبات الطيارين', '/riders-delivery-orders'),
                    $this->page('riders', 'الطيارين', '/riders'),
                    $this->page('districts', 'المناطق', '/districts'),
                ],
            ],
            [
                'key' => 'menu',
                'name' => 'المنيو والعروض',
                'pages' => [
                    $this->page('menu_categories', 'التصنيفات', '/MenuCategories'),
                    $this->page('menu_items', 'الأصناف', '/MenuItems'),
                    $this->page('menu_packages', 'العروض والباكدجات', '/MenuPackages'),
                    $this->page('offers', 'العروض والخصومات', '/offers'),
                ],
            ],
            [
                'key' => 'inventory',
                'name' => 'المخزون والمشتريات',
                'pages' => [
                    $this->page('ingredients', 'المكونات', '/ingredients'),
                    $this->page('stock_movements', 'حركات المخزون', '/stock-movements'),
                    $this->page('stock_counts', 'جرد المخزون', '/stock-counts'),
                    $this->page('stock_transfers', 'طلبات وتحويلات المخازن', '/stock-transfers'),
                    $this->page('suppliers', 'الموردين', '/suppliers'),
                    $this->page('purchase_orders', 'فواتير الشراء', '/purchase-orders'),
                ],
            ],
            [
                'key' => 'customers',
                'name' => 'العملاء',
                'pages' => [
                    $this->page('customers', 'إدارة العملاء', '/customers'),
                ],
            ],
            [
                'key' => 'finance',
                'name' => 'الإدارة المالية',
                'pages' => [
                    $this->page('business_days', 'أيام العمل', '/business-days'),
                    $this->page('staff_shifts', 'شيفتات الموظفين', '/staff-shifts'),
                    $this->page('current_shift_report', 'تقرير ورديتي الحالية', '/staff-shifts/current-report'),
                    $this->page('expenses', 'المصروفات', '/expenses'),
                    $this->page('expense_summary', 'ملخص المصروفات', '/expenses/summary'),
                    $this->page('expense_categories', 'تصنيفات المصروفات', '/expense-categories'),
                    $this->page('item_cost', 'تكلفة الصنف', '/expenses/item-cost'),
                ],
            ],
            [
                'key' => 'reports',
                'name' => 'التقارير والتحليلات',
                'pages' => [
                    $this->page('reports', 'التقارير', '/Reports'),
                    $this->page('advanced_reports', 'التقارير المتقدمة', '/advanced-reports'),
                    $this->page('intelligence', 'الذكاء الاصطناعي', '/Intelligence'),
                ],
            ],
            [
                'key' => 'settings',
                'name' => 'الإدارة والإعدادات',
                'pages' => [
                    $this->page('branches', 'التحكم في الفروع', '/branches'),
                    $this->page('staff', 'الموظفين', '/staff'),
                    $this->page('roles', 'الأدوار والصلاحيات', '/roles'),
                    $this->page('printers', 'إدارة الطابعات', '/printer-routing'),
                    $this->page('audit_log', 'متابعة حركات النظام', '/audit-log'),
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
     * @return array{key: string, name: string, path: string, permission: string, api_permission: string}
     */
    private function page(string $key, string $name, string $path): array
    {
        return [
            'key' => $key,
            'name' => $name,
            'path' => $path,
            'permission' => self::PREFIX.$key,
            'api_permission' => self::DEFAULT_GRANTS[$key],
        ];
    }
}
