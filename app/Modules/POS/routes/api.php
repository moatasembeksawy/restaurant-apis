<?php

declare(strict_types=1);

use App\Modules\POS\Billing\Http\Controllers\InvoiceController;
use App\Modules\POS\Billing\Http\Controllers\PaymentController;
use App\Modules\POS\Billing\Http\Controllers\ReportController;
use App\Modules\POS\Kitchen\Http\Controllers\KitchenController;
use App\Modules\POS\Menu\Http\Controllers\MenuBranchController;
use App\Modules\POS\Menu\Http\Controllers\MenuCategoryController;
use App\Modules\POS\Menu\Http\Controllers\MenuItemController;
use App\Modules\POS\Offers\Http\Controllers\OfferController;
use App\Modules\POS\Offline\Http\Controllers\OfflineHubController;
use App\Modules\POS\Offline\Http\Controllers\OfflineSyncController;
use App\Modules\POS\Orders\Http\Controllers\OrderController;
use App\Modules\POS\Orders\Http\Controllers\OrderItemController;
use App\Modules\POS\Packages\Http\Controllers\MenuPackageController;
use App\Modules\POS\Print\Http\Controllers\KitchenStationController;
use App\Modules\POS\Print\Http\Controllers\PrintController;
use App\Modules\POS\Print\Http\Controllers\PrinterController;
use App\Modules\POS\Print\Http\Controllers\PrintSettingsController;
use App\Modules\POS\Tables\Http\Controllers\TableController;
use Illuminate\Support\Facades\Route;

// ── Floor Tables ───────────────────────────────────────────────────────────────
Route::middleware('permission:tables.view')->group(function (): void {
    Route::get('tables', [TableController::class, 'index']);
    Route::get('tables/{table}', [TableController::class, 'show']);
});
Route::post('tables', [TableController::class, 'store'])->middleware('permission:tables.create');
Route::match(['put', 'patch'], 'tables/{table}', [TableController::class, 'update'])->middleware('permission:tables.update');
Route::delete('tables/{table}', [TableController::class, 'destroy'])->middleware('permission:tables.delete');
Route::patch('tables/{table}/status', [TableController::class, 'updateStatus'])->middleware('permission:tables.update');

// ── Menu ───────────────────────────────────────────────────────────────────────
Route::middleware('permission:menu.view')->group(function (): void {
    Route::get('menu/categories', [MenuCategoryController::class, 'index']);
    Route::get('menu/categories/{category}', [MenuCategoryController::class, 'show']);
    Route::get('menu/items', [MenuItemController::class, 'index']);
    Route::get('menu/items/{item}', [MenuItemController::class, 'show']);
    Route::get('menu/branches/{branch}', [MenuBranchController::class, 'show']);
});
Route::put('menu/branches/{branch}/categories/{category}', [MenuBranchController::class, 'updateCategory'])->middleware('permission:menu.update');
Route::put('menu/branches/{branch}/items/{item}', [MenuBranchController::class, 'updateItem'])->middleware('permission:menu.update');
Route::post('menu/categories', [MenuCategoryController::class, 'store'])->middleware('permission:menu.create');
Route::match(['put', 'patch'], 'menu/categories/{category}', [MenuCategoryController::class, 'update'])->middleware('permission:menu.update');
Route::delete('menu/categories/{category}', [MenuCategoryController::class, 'destroy'])->middleware('permission:menu.delete');
Route::post('menu/categories/{category}/photo', [MenuCategoryController::class, 'uploadPhoto'])->middleware('permission:menu.update');
Route::delete('menu/categories/{category}/photo', [MenuCategoryController::class, 'deletePhoto'])->middleware('permission:menu.update');
Route::post('menu/items', [MenuItemController::class, 'store'])->middleware('permission:menu.create');
Route::match(['put', 'patch'], 'menu/items/{item}', [MenuItemController::class, 'update'])->middleware('permission:menu.update');
Route::delete('menu/items/{item}', [MenuItemController::class, 'destroy'])->middleware('permission:menu.delete');
Route::patch('menu/items/{item}/toggle', [MenuItemController::class, 'toggle'])->middleware('permission:menu.update');
Route::post('menu/items/{item}/photo', [MenuItemController::class, 'uploadPhoto'])->middleware('permission:menu.update');
Route::delete('menu/items/{item}/photo', [MenuItemController::class, 'deletePhoto'])->middleware('permission:menu.update');

// ── Offline POS synchronization ──────────────────────────────────────────────
Route::middleware('permission:orders.create')->prefix('offline')->group(function (): void {
    Route::get('bootstrap', [OfflineSyncController::class, 'bootstrap']);
    Route::get('changes', [OfflineSyncController::class, 'changes']);
    Route::post('sync', [OfflineSyncController::class, 'sync']);
    Route::get('hubs', [OfflineHubController::class, 'show']);
    Route::post('hubs', [OfflineHubController::class, 'store']);
    Route::post('hubs/{hub}/heartbeat', [OfflineHubController::class, 'heartbeat']);
});

Route::middleware('feature:menu_packages')->group(function (): void {
    Route::middleware('permission:menu.view')->group(function (): void {
        Route::get('menu/packages', [MenuPackageController::class, 'index']);
        Route::get('menu/packages/{package}', [MenuPackageController::class, 'show']);
    });
    Route::post('menu/packages', [MenuPackageController::class, 'store'])->middleware('permission:menu.create');
    Route::match(['put', 'patch'], 'menu/packages/{package}', [MenuPackageController::class, 'update'])->middleware('permission:menu.update');
    Route::delete('menu/packages/{package}', [MenuPackageController::class, 'destroy'])->middleware('permission:menu.delete');
    Route::patch('menu/packages/{package}/toggle', [MenuPackageController::class, 'toggle'])->middleware('permission:menu.update');
    Route::post('menu/packages/{package}/photo', [MenuPackageController::class, 'uploadPhoto'])->middleware('permission:menu.update');
    Route::delete('menu/packages/{package}/photo', [MenuPackageController::class, 'deletePhoto'])->middleware('permission:menu.update');
});

Route::middleware('feature:offers')->group(function (): void {
    Route::middleware('permission:offers.view')->group(function (): void {
        Route::get('offers', [OfferController::class, 'index']);
        Route::get('offers/{offer}', [OfferController::class, 'show']);
        Route::post('offers/preview', [OfferController::class, 'preview']);
    });
    Route::middleware('permission:offers.manage')->group(function (): void {
        Route::post('offers', [OfferController::class, 'store']);
        Route::match(['put', 'patch'], 'offers/{offer}', [OfferController::class, 'update']);
        Route::delete('offers/{offer}', [OfferController::class, 'destroy']);
        Route::patch('offers/{offer}/toggle', [OfferController::class, 'toggle']);
    });
});

// ── Printing & kitchen routing ────────────────────────────────────────────────
Route::middleware('permission:printing.view')->group(function (): void {
    Route::get('print/settings', [PrintSettingsController::class, 'show']);
    Route::get('print/printers', [PrinterController::class, 'index']);
    Route::get('print/stations', [KitchenStationController::class, 'index']);
});
Route::middleware('permission:printing.manage')->group(function (): void {
    Route::patch('print/settings/{branch}', [PrintSettingsController::class, 'update']);
    Route::post('print/printers', [PrinterController::class, 'store']);
    Route::patch('print/printers/{printer}', [PrinterController::class, 'update']);
    Route::delete('print/printers/{printer}', [PrinterController::class, 'destroy']);
    Route::post('print/stations', [KitchenStationController::class, 'store']);
    Route::patch('print/stations/{station}', [KitchenStationController::class, 'update']);
    Route::delete('print/stations/{station}', [KitchenStationController::class, 'destroy']);
    Route::put('print/routes/categories/{category}', [PrintSettingsController::class, 'replaceCategoryRoutes']);
    Route::put('print/routes/items/{item}', [PrintSettingsController::class, 'replaceItemRoutes']);
});

// ── Orders ─────────────────────────────────────────────────────────────────────
Route::middleware('permission:orders.view')->group(function (): void {
    Route::get('orders', [OrderController::class, 'index']);
    Route::get('orders/{order}', [OrderController::class, 'show']);
    Route::get('orders/{order}/print/kitchen', [PrintController::class, 'kitchenTicket']);
    Route::get('orders/{order}/print/receipt', [PrintController::class, 'receipt']);
});
Route::get('orders/{order}/print/kitchen/jobs', [PrintController::class, 'kitchenJobs'])
    ->middleware('permission:printing.execute');
Route::post('orders', [OrderController::class, 'store'])->middleware('permission:orders.create');
Route::match(['put', 'patch'], 'orders/{order}', [OrderController::class, 'update'])->middleware('permission:orders.update');
Route::patch('orders/{order}/status', [OrderController::class, 'updateStatus'])->middleware('permission:orders.update');
Route::post('orders/{order}/items', [OrderItemController::class, 'store'])->middleware('permission:orders.update');
Route::match(['put', 'patch'], 'orders/{order}/items/{item}', [OrderItemController::class, 'update'])->middleware('permission:orders.update');
Route::delete('orders/{order}/items/{item}', [OrderItemController::class, 'destroy'])->middleware('permission:orders.update');

// ── Kitchen Display ────────────────────────────────────────────────────────────
Route::middleware('feature:kitchen_display')->group(function (): void {
    Route::get('kitchen/queue', [KitchenController::class, 'queue'])->middleware('permission:kitchen.view');
    Route::patch('kitchen/items/{item}/done', [KitchenController::class, 'markDone'])->middleware('permission:kitchen.update');
});

// ── Payments & Billing ─────────────────────────────────────────────────────────
Route::post('orders/{order}/pay', [PaymentController::class, 'settle'])->middleware('permission:payments.process');
Route::post('orders/{order}/refund', [PaymentController::class, 'refund'])->middleware('permission:payments.refund');
Route::middleware('permission:payments.process')->group(function (): void {
    Route::get('invoices/failed', [InvoiceController::class, 'failed']);
    Route::get('invoices/{invoice}', [InvoiceController::class, 'show']);
    Route::post('invoices/{invoice}/resubmit', [InvoiceController::class, 'resubmit']);
});
Route::middleware('permission:reports.view')->group(function (): void {
    Route::get('reports/daily', [ReportController::class, 'daily']);
    Route::get('reports/cash-summary', [ReportController::class, 'cashSummary']);
    Route::get('reports/top-items', [ReportController::class, 'topItems']);
});
