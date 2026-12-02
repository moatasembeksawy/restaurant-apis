<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Stock\Http\Resources;

use App\Modules\Inventory\Stock\Models\Inventory;
use App\Modules\Inventory\Stock\Models\InventoryStock;
use App\Shared\Support\Http\Resources\ModelResource;
use Illuminate\Http\Request;

class IngredientResource extends ModelResource
{
    /** @return array<string, mixed> */
    protected function extras(Request $request): array
    {
        if (! $this->resource->relationLoaded('stocks')) {
            return [];
        }

        $stocks = $this->resource->stocks;

        return [
            'total_stock' => round((float) $stocks->sum('current_stock'), 3),
            'inventory_count' => $stocks->count(),
            'branch_count' => $stocks->count(),
            'stocks' => $stocks->map(function (InventoryStock $row): array {
                $inventory = $row->relationLoaded('inventory') && $row->inventory instanceof Inventory
                    ? $row->inventory
                    : null;

                return [
                    'id' => $row->id,
                    'inventory_id' => $row->inventory_id,
                    'inventory_name' => $inventory?->name,
                    'inventory_name_ar' => $inventory?->name_ar,
                    'branch_id' => $inventory?->branch_id,
                    'current_stock' => $row->current_stock,
                    'reorder_level' => $row->reorder_level,
                    'unit_cost' => $row->unit_cost,
                    'is_active' => $row->is_active,
                ];
            })->values()->all(),
        ];
    }
}
