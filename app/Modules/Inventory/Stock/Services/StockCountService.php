<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Stock\Services;

use App\Models\User;
use App\Modules\Inventory\Stock\Models\Ingredient;
use App\Modules\Inventory\Stock\Models\Inventory;
use App\Modules\Inventory\Stock\Models\InventoryStock;
use App\Modules\Inventory\Stock\Models\StockCount;
use App\Modules\Inventory\Stock\Models\StockCountLine;
use App\Shared\Support\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class StockCountService
{
    public function __construct(
        private readonly StockService $stock,
        private readonly IngredientService $ingredients,
    ) {}

    public function start(Inventory $inventory, User $user, ?string $notes = null): StockCount
    {
        if (! $inventory->is_active) {
            throw new InvalidArgumentException('This inventory is inactive.');
        }

        $count = StockCount::create([
            'inventory_id' => $inventory->id,
            'user_id' => $user->id,
            'status' => 'draft',
            'notes' => $notes,
        ]);

        AuditLogger::log('inventory.stock_count.started', $count, [
            'inventory_id' => $inventory->id,
        ]);

        return $count->load(['inventory:id,name,name_ar,branch_id', 'user:id,name']);
    }

    public function upsertLine(StockCount $count, Ingredient $ingredient, float $countedQuantity): StockCountLine
    {
        if ($count->status !== 'draft') {
            throw new InvalidArgumentException('Only draft stock counts can be edited.');
        }

        $stockRow = $this->ingredients->stockIn($ingredient->id, (int) $count->inventory_id);

        if (! $stockRow) {
            throw new InvalidArgumentException('Ingredient does not belong to this inventory.');
        }

        $systemQuantity = (float) $stockRow->current_stock;
        $variance = round($countedQuantity - $systemQuantity, 4);

        return StockCountLine::updateOrCreate(
            [
                'stock_count_id' => $count->id,
                'ingredient_id' => $ingredient->id,
            ],
            [
                'system_quantity' => $systemQuantity,
                'counted_quantity' => $countedQuantity,
                'variance' => $variance,
            ],
        )->load('ingredient');
    }

    public function complete(StockCount $count, User $user): StockCount
    {
        if ($count->status !== 'draft') {
            throw new InvalidArgumentException('Stock count is not in draft status.');
        }

        if ($count->lines()->count() === 0) {
            throw new InvalidArgumentException('Add at least one counted line before completing.');
        }

        DB::transaction(function () use ($count, $user): void {
            $count->load('lines.ingredient');

            foreach ($count->lines as $line) {
                $stockRow = $this->ingredients->stockIn(
                    (int) $line->ingredient_id,
                    (int) $count->inventory_id,
                );

                if (! $stockRow) {
                    continue;
                }

                $current = (float) $stockRow->current_stock;
                $target = (float) $line->counted_quantity;
                $diff = round($target - $current, 4);

                if ($diff > 0) {
                    $this->stock->recordMovement(
                        stock: $stockRow,
                        type: 'adjustment',
                        quantity: $diff,
                        user: $user,
                        reference: $count,
                        notes: "Stock count #{$count->id} reconciliation",
                        adjustmentDirection: 'in',
                    );
                } elseif ($diff < 0) {
                    $this->stock->recordMovement(
                        stock: $stockRow,
                        type: 'adjustment',
                        quantity: abs($diff),
                        user: $user,
                        reference: $count,
                        notes: "Stock count #{$count->id} reconciliation",
                        adjustmentDirection: 'out',
                    );
                }
            }

            $count->update([
                'status' => 'completed',
                'completed_at' => now(),
            ]);
        });

        AuditLogger::log('inventory.stock_count.completed', $count->fresh(), [
            'lines' => $count->lines()->count(),
        ]);

        return $count->fresh(['inventory:id,name,name_ar,branch_id', 'user:id,name', 'lines.ingredient']);
    }

    public function cancel(StockCount $count): StockCount
    {
        if ($count->status !== 'draft') {
            throw new InvalidArgumentException('Only draft stock counts can be cancelled.');
        }

        $count->update(['status' => 'cancelled']);

        AuditLogger::log('inventory.stock_count.cancelled', $count);

        return $count->fresh(['inventory:id,name,name_ar,branch_id', 'user:id,name']);
    }

    /** @return array<string, mixed> */
    public function format(StockCount $count): array
    {
        $count->loadMissing(['inventory:id,name,name_ar,branch_id', 'user:id,name', 'lines.ingredient']);

        $stocks = InventoryStock::query()
            ->where('inventory_id', $count->inventory_id)
            ->whereIn('ingredient_id', $count->lines->pluck('ingredient_id'))
            ->get()
            ->keyBy('ingredient_id');

        return [
            'id' => $count->id,
            'inventory_id' => $count->inventory_id,
            'branch_id' => $count->inventory?->branch_id,
            'inventory' => $count->inventory ? [
                'id' => $count->inventory->id,
                'name' => $count->inventory->name,
                'name_ar' => $count->inventory->name_ar,
                'branch_id' => $count->inventory->branch_id,
            ] : null,
            'status' => $count->status,
            'notes' => $count->notes,
            'completed_at' => $count->completed_at?->toISOString(),
            'created_by' => $count->user ? [
                'id' => $count->user->id,
                'name' => $count->user->name,
            ] : null,
            'lines' => $count->lines->map(function (StockCountLine $line) use ($stocks): array {
                $stockRow = $stocks->get($line->ingredient_id);

                return [
                    'id' => $line->id,
                    'ingredient_id' => $line->ingredient_id,
                    'name_ar' => $line->ingredient->name_ar,
                    'unit' => $line->ingredient->unit,
                    'system_quantity' => (float) $line->system_quantity,
                    'counted_quantity' => (float) $line->counted_quantity,
                    'variance' => (float) $line->variance,
                    'current_stock' => (float) ($stockRow instanceof InventoryStock
                        ? $stockRow->current_stock
                        : $line->system_quantity),
                ];
            })->values()->all(),
            'created_at' => $count->created_at?->toISOString(),
        ];
    }
}
