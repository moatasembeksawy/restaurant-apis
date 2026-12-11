<?php

declare(strict_types=1);

use App\Modules\Platform\Http\Controllers\AdminAuthController;
use App\Modules\Platform\Http\Controllers\AdminDashboardController;
use App\Modules\Platform\Http\Controllers\AdminQRMenuThemeController;
use App\Modules\Platform\Http\Controllers\AdminTenantController;
use Illuminate\Support\Facades\Route;

Route::post('auth/login', [AdminAuthController::class, 'login']);

Route::middleware(['auth:sanctum', 'platform.admin'])->group(function (): void {
    Route::get('auth/me', [AdminAuthController::class, 'me']);
    Route::post('auth/logout', [AdminAuthController::class, 'logout']);

    Route::get('dashboard', [AdminDashboardController::class, 'stats']);

    Route::get('tenants', [AdminTenantController::class, 'index']);
    Route::post('tenants', [AdminTenantController::class, 'store']);
    Route::get('tenants/{tenant}', [AdminTenantController::class, 'show']);
    Route::patch('tenants/{tenant}', [AdminTenantController::class, 'update']);
    Route::patch('tenants/{tenant}/plan', [AdminTenantController::class, 'updatePlan']);
    Route::patch('tenants/{tenant}/status', [AdminTenantController::class, 'updateStatus']);
    Route::patch('tenants/{tenant}/features', [AdminTenantController::class, 'updateFeatures']);
    Route::post('tenants/{tenant}/impersonate', [AdminTenantController::class, 'impersonate']);
    Route::post('tenants/{tenant}/financial-data', [AdminTenantController::class, 'purgeFinancialData']);

    Route::get('qr-menu-themes', [AdminQRMenuThemeController::class, 'index']);
    Route::post('qr-menu-themes', [AdminQRMenuThemeController::class, 'store']);
    Route::get('qr-menu-themes/{theme}', [AdminQRMenuThemeController::class, 'show'])->whereNumber('theme');
    Route::patch('qr-menu-themes/{theme}', [AdminQRMenuThemeController::class, 'update'])->whereNumber('theme');
    Route::delete('qr-menu-themes/{theme}', [AdminQRMenuThemeController::class, 'destroy'])->whereNumber('theme');
    Route::post('qr-menu-themes/{theme}/files', [AdminQRMenuThemeController::class, 'storeFiles'])->whereNumber('theme');
    Route::delete('qr-menu-themes/{theme}/files/{file}', [AdminQRMenuThemeController::class, 'destroyFile'])
        ->whereNumber('theme')
        ->whereNumber('file');
});
