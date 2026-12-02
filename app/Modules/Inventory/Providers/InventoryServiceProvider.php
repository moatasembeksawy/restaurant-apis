<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Providers;

use App\Modules\Inventory\Stock\Services\IngredientService;
use App\Modules\Inventory\Stock\Services\InventoryService;
use App\Modules\Inventory\Stock\Services\StockService;
use App\Modules\Inventory\Stock\Services\StockTransferService;
use App\Modules\Tenant\Models\Branch;
use Illuminate\Support\ServiceProvider;

class InventoryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(IngredientService::class);
        $this->app->singleton(InventoryService::class);
        $this->app->singleton(StockService::class);
        $this->app->singleton(StockTransferService::class);
    }

    public function boot(): void
    {
        Branch::created(function (Branch $branch): void {
            $this->app->make(InventoryService::class)->createForBranch($branch);
        });
    }
}
