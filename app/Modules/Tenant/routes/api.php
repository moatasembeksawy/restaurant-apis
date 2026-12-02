<?php

declare(strict_types=1);

use App\Modules\Tenant\BusinessDays\Http\Controllers\BusinessDayController;
use App\Modules\Tenant\Districts\Http\Controllers\DistrictController;
use App\Modules\Tenant\Finance\Http\Controllers\CashMovementController;
use App\Modules\Tenant\Finance\Http\Controllers\ExpenseCategoryController;
use App\Modules\Tenant\Finance\Http\Controllers\ExpenseController;
use App\Modules\Tenant\Http\Controllers\AuditLogController;
use App\Modules\Tenant\Http\Controllers\BranchController;
use App\Modules\Tenant\Http\Controllers\ETASettingsController;
use App\Modules\Tenant\Http\Controllers\OpsController;
use App\Modules\Tenant\Http\Controllers\StaffController;
use App\Modules\Tenant\Http\Controllers\SubscriptionController;
use App\Modules\Tenant\Http\Controllers\TenantSettingsController;
use App\Modules\Tenant\Navigation\Http\Controllers\PageController;
use App\Modules\Tenant\Reports\Http\Controllers\BranchReportController;
use App\Modules\Tenant\Roles\Http\Controllers\PermissionController;
use App\Modules\Tenant\Roles\Http\Controllers\RoleController;
use App\Modules\Tenant\Staff\Http\Controllers\StaffShiftController;
use Illuminate\Support\Facades\Route;

Route::middleware('permission:business_days.view')->group(function (): void {
    Route::get('business-days', [BusinessDayController::class, 'index']);
    Route::get('business-days/current', [BusinessDayController::class, 'current']);
    Route::get('business-days/{businessDay}', [BusinessDayController::class, 'show']);
    Route::get('business-days/{businessDay}/report', [BusinessDayController::class, 'report']);
    Route::get('business-days/{businessDay}/remaining-stock', [BusinessDayController::class, 'remainingStock']);
});
Route::middleware('permission:business_days.manage')->group(function (): void {
    Route::post('business-days/open', [BusinessDayController::class, 'open']);
    Route::post('business-days/{businessDay}/close', [BusinessDayController::class, 'close']);
    Route::post('business-days/{businessDay}/waste', [BusinessDayController::class, 'waste'])
        ->middleware('feature:waste_log');
    Route::post('business-days/{businessDay}/return-stock', [BusinessDayController::class, 'returnStock'])
        ->middleware(['feature:inventory', 'feature:multi_branch']);
});

Route::middleware('permission:subscription.view')->get('subscription', [SubscriptionController::class, 'show']);
Route::middleware('permission:subscription.manage')->group(function (): void {
    Route::post('subscription/upgrade', [SubscriptionController::class, 'upgrade']);
    Route::post('subscription/downgrade', [SubscriptionController::class, 'downgrade']);
    Route::post('subscription/downgrade/cancel', [SubscriptionController::class, 'cancelPendingDowngrade']);
});
Route::middleware('permission:subscription.cancel')->group(function (): void {
    Route::post('subscription/cancel', [SubscriptionController::class, 'cancel']);
    Route::post('subscription/resume', [SubscriptionController::class, 'resume']);
});
Route::middleware('permission:branches.view')->get('branches', [BranchController::class, 'index']);
Route::middleware('permission:branches.manage')->group(function (): void {
    Route::post('branches', [BranchController::class, 'store']);
    Route::patch('branches/{branch}', [BranchController::class, 'update']);
});
Route::get('audit-log', [AuditLogController::class, 'index'])
    ->middleware(['feature:audit_log', 'permission:audit.view']);

Route::middleware('feature:staff_shifts')->group(function (): void {
    Route::middleware('permission:shifts.view')->group(function (): void {
        Route::get('staff/shifts', [StaffShiftController::class, 'index']);
        Route::get('staff/shifts/active', [StaffShiftController::class, 'active']);
        Route::get('staff/shifts/current', [StaffShiftController::class, 'current']);
        Route::get('staff/shifts/{shift}', [StaffShiftController::class, 'show']);
        Route::get('staff/shifts/{shift}/items', [StaffShiftController::class, 'items']);
    });
    Route::middleware('permission:shifts.operate')->group(function (): void {
        Route::post('staff/shifts/clock-in', [StaffShiftController::class, 'clockIn']);
        Route::post('staff/shifts/clock-out', [StaffShiftController::class, 'clockOut']);
    });
    Route::get('staff/shifts/{shift}/cash-movements', [CashMovementController::class, 'index'])
        ->middleware('permission:cash_movements.view');
    Route::post('staff/shifts/{shift}/cash-movements', [CashMovementController::class, 'store'])
        ->middleware('permission:cash_movements.create');
    Route::post('cash-movements/{movement}/reverse', [CashMovementController::class, 'reverse'])
        ->middleware('permission:cash_movements.reverse');
});

Route::get('expense-categories', [ExpenseCategoryController::class, 'index'])
    ->middleware('permission:expenses.view');
Route::middleware('permission:expense_categories.manage')->group(function (): void {
    Route::post('expense-categories', [ExpenseCategoryController::class, 'store']);
    Route::patch('expense-categories/{expenseCategory}', [ExpenseCategoryController::class, 'update']);
});
Route::middleware('permission:expenses.view')->group(function (): void {
    Route::get('expenses', [ExpenseController::class, 'index']);
    Route::get('expenses/summary', [ExpenseController::class, 'summary']);
    Route::get('expenses/item-cost', [ExpenseController::class, 'itemCost']);
    Route::get('expenses/{expense}', [ExpenseController::class, 'show']);
});
Route::post('expenses', [ExpenseController::class, 'store'])
    ->middleware('permission:expenses.create');
Route::middleware('permission:expenses.approve')->group(function (): void {
    Route::post('expenses/{expense}/approve', [ExpenseController::class, 'approve']);
    Route::post('expenses/{expense}/void', [ExpenseController::class, 'void']);
});

Route::get('pages', [PageController::class, 'index']);

Route::middleware('permission:users.view')->group(function (): void {
    Route::get('permissions', [PermissionController::class, 'index']);
    Route::get('permissions/{permission}', [PermissionController::class, 'show'])->whereNumber('permission');
    Route::get('roles', [RoleController::class, 'index']);
    Route::get('roles/{role}', [RoleController::class, 'show'])->whereNumber('role');
});

Route::middleware('permission:users.manage')->group(function (): void {
    Route::post('roles', [RoleController::class, 'store']);
    Route::match(['put', 'patch'], 'roles/{role}', [RoleController::class, 'update'])->whereNumber('role');
    Route::delete('roles/{role}', [RoleController::class, 'destroy'])->whereNumber('role');
    Route::put('roles/{role}/permissions', [RoleController::class, 'syncPermissions'])->whereNumber('role');
    Route::post('roles/{role}/permissions', [RoleController::class, 'attachPermissions'])->whereNumber('role');
    Route::delete('roles/{role}/permissions/{permission}', [RoleController::class, 'detachPermission'])
        ->whereNumber('role')
        ->whereNumber('permission');
});

Route::get('staff', [StaffController::class, 'index'])->middleware('permission:staff.view');
Route::middleware('permission:staff.manage')->group(function (): void {
    Route::post('staff', [StaffController::class, 'store']);
    Route::get('staff/{staff}', [StaffController::class, 'show']);
    Route::patch('staff/{staff}', [StaffController::class, 'update']);
    Route::post('staff/{staff}/deactivate', [StaffController::class, 'deactivate']);
});

Route::get('settings', [TenantSettingsController::class, 'show']);
Route::patch('settings', [TenantSettingsController::class, 'update']);
Route::post('settings/logo', [TenantSettingsController::class, 'uploadLogo']);
Route::delete('settings/logo', [TenantSettingsController::class, 'deleteLogo']);
Route::get('settings/domain', [TenantSettingsController::class, 'domainStatus']);
Route::post('settings/domain/verify', [TenantSettingsController::class, 'verifyDomain']);

Route::get('settings/districts', [DistrictController::class, 'index']);
Route::post('settings/districts', [DistrictController::class, 'store']);
Route::patch('settings/districts/{district}', [DistrictController::class, 'update']);
Route::delete('settings/districts/{district}', [DistrictController::class, 'destroy']);

Route::get('settings/eta', [ETASettingsController::class, 'show']);
Route::patch('settings/eta', [ETASettingsController::class, 'update']);
Route::post('settings/eta/certificate', [ETASettingsController::class, 'uploadCertificate']);
Route::delete('settings/eta/certificate', [ETASettingsController::class, 'deleteCertificate']);

Route::get('ops/health', [OpsController::class, 'health']);

Route::middleware('feature:multi_branch')->group(function (): void {
    Route::get('reports/branches/compare', [BranchReportController::class, 'compare'])
        ->middleware('permission:reports.view');
});
