<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Stock\Services;

use App\Models\User;
use App\Modules\Inventory\Recipes\Models\Recipe;
use App\Modules\Inventory\Stock\Models\Ingredient;
use App\Modules\Inventory\Stock\Models\InventoryStock;
use App\Modules\Inventory\Stock\Models\StockMovement;
use App\Modules\Inventory\Suppliers\Models\PurchaseOrder;
use App\Modules\POS\Menu\Models\MenuItem;
use App\Modules\POS\Menu\Models\MenuItemPart;
use App\Modules\POS\Menu\Models\MenuItemSize;
use App\Modules\POS\Orders\Models\Order;
use App\Modules\POS\Orders\Models\OrderItem;
use App\Modules\Tenant\BusinessDays\Models\BusinessDay;
use App\Shared\Support\Audit\AuditLogger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class StockService
{
    /** @var array<string, int> */
    private const DIRECTION = [
        'purchase' => 1,
        'waste' => -1,
        'sale' => -1,
        'adjustment' => 1,
        'refund' => 1,
        'transfer_in' => 1,
        'transfer_out' => -1,
        'production' => -1,
    ];

    public function __construct(private readonly IngredientService $ingredients) {}

    public function recordMovement(
        InventoryStock $stock,
        string $type,
        float $quantity,
        ?User $user = null,
        ?float $unitCost = null,
        ?string $notes = null,
        ?Model $reference = null,
        ?int $branchId = null,
        ?string $adjustmentDirection = null,
        ?int $businessDayId = null,
    ): StockMovement {
        if ($quantity <= 0) {
            throw new InvalidArgumentException('Quantity must be greater than zero.');
        }

        if (! isset(self::DIRECTION[$type])) {
            throw new InvalidArgumentException(__('Invalid movement type: :type', ['type' => $type]));
        }

        return DB::transaction(function () use ($stock, $type, $quantity, $user, $unitCost, $notes, $reference, $branchId, $adjustmentDirection, $businessDayId): StockMovement {
            $stock = InventoryStock::query()->lockForUpdate()->findOrFail($stock->id);
            $movementBranchId = $branchId ?? $stock->branch_id;
            $businessDayId ??= $reference instanceof Order
                ? $reference->business_day_id
                : BusinessDay::query()
                    ->where('branch_id', $movementBranchId)
                    ->where('status', BusinessDay::STATUS_OPEN)
                    ->value('id');

            $signedQty = match ($type) {
                'adjustment' => $adjustmentDirection === 'out' ? -$quantity : $quantity,
                default => $quantity * self::DIRECTION[$type],
            };

            $newStock = (float) $stock->current_stock + $signedQty;

            if ($newStock < 0) {
                throw new RuntimeException(__('Insufficient stock for :ingredient.', ['ingredient' => $stock->name_ar]));
            }

            $movement = StockMovement::create([
                'ingredient_id' => $stock->ingredient_id,
                'branch_id' => $movementBranchId,
                'business_day_id' => $businessDayId,
                'user_id' => $user?->id,
                'type' => $type,
                'quantity' => $quantity,
                'unit_cost' => $unitCost ?? $stock->unit_cost,
                'notes' => $notes,
                'reference_type' => $reference ? $reference::class : null,
                'reference_id' => $reference?->getKey(),
            ]);

            $stock->update(['current_stock' => $newStock]);

            if ($unitCost !== null && in_array($type, ['purchase', 'transfer_in'], true)) {
                $this->updateWeightedAverageCost(
                    $stock->fresh() ?? $stock,
                    $quantity,
                    $unitCost,
                    syncIngredientDefault: $type === 'purchase',
                );

                if ($type === 'purchase') {
                    $this->refreshMenuItemsCostForIngredient($stock->ingredient_id);
                }
            }

            AuditLogger::log("inventory.{$type}", $movement, [
                'ingredient_id' => $stock->ingredient_id,
                'quantity' => $quantity,
                'new_stock' => $newStock,
            ]);

            return $movement;
        });
    }

    public function deductForOrder(Order $order): void
    {
        if (StockMovement::query()
            ->where('reference_type', Order::class)
            ->where('reference_id', $order->id)
            ->where('type', 'sale')
            ->exists()) {
            return;
        }

        $order->load('items');

        DB::transaction(function () use ($order): void {
            foreach ($order->items as $orderItem) {
                if (! $orderItem->menu_item_id) {
                    continue;
                }

                $skipIngredientIds = $this->deductWeightSelections($order, $orderItem);

                $recipes = $this->effectiveRecipe(
                    (int) $orderItem->menu_item_id,
                    $orderItem->menu_item_size_id !== null ? (int) $orderItem->menu_item_size_id : null,
                );

                foreach ($recipes as $recipe) {
                    if (isset($skipIngredientIds[(int) $recipe->ingredient_id])) {
                        continue;
                    }

                    $this->deductSale(
                        $order,
                        $orderItem,
                        (int) $recipe->ingredient_id,
                        (float) $recipe->quantity * (int) $orderItem->quantity,
                    );
                }
            }
        });
    }

    /**
     * @return array<int, true>
     */
    private function deductWeightSelections(Order $order, OrderItem $orderItem): array
    {
        $selections = $orderItem->selections;
        if ($selections === null || $selections === []) {
            return [];
        }

        $handled = [];

        foreach ($selections as $selection) {
            if (! is_array($selection) || ($selection['type'] ?? null) !== MenuItemPart::TYPE_WEIGHT) {
                continue;
            }

            $ingredientId = (int) ($selection['ingredient_id'] ?? 0);
            $quantity = (float) ($selection['quantity'] ?? 0);
            $unit = (string) ($selection['unit'] ?? 'g');

            if ($ingredientId < 1 || $quantity <= 0) {
                continue;
            }

            $ingredient = Ingredient::query()->find($ingredientId);
            if (! $ingredient instanceof Ingredient) {
                continue;
            }

            $deductQty = Ingredient::convertQuantity($quantity, $unit, (string) $ingredient->unit)
                * (int) $orderItem->quantity;

            $this->deductSale($order, $orderItem, $ingredientId, $deductQty);
            $handled[$ingredientId] = true;
        }

        if ($handled === []) {
            return [];
        }

        $menuItem = MenuItem::query()
            ->with(['parts.options'])
            ->find($orderItem->menu_item_id);

        if (! $menuItem instanceof MenuItem) {
            return $handled;
        }

        foreach ($menuItem->parts as $part) {
            if (! $part->isWeight()) {
                continue;
            }

            if ($part->ingredient_id) {
                $handled[(int) $part->ingredient_id] = true;
            }

            foreach ($part->options as $option) {
                if ($option->ingredient_id) {
                    $handled[(int) $option->ingredient_id] = true;
                }
            }
        }

        return $handled;
    }

    private function deductSale(Order $order, OrderItem $orderItem, int $ingredientId, float $quantity): void
    {
        if ($quantity <= 0) {
            return;
        }

        $stockRow = $this->ingredients->stockAtBranch($ingredientId, $order->branch_id);

        if (! $stockRow) {
            return;
        }

        try {
            $this->recordMovement(
                stock: $stockRow,
                type: 'sale',
                quantity: $quantity,
                reference: $order,
                branchId: $order->branch_id,
                notes: "Order #{$order->id} — {$orderItem->item_name_ar}",
            );
        } catch (RuntimeException $e) {
            throw new InvalidArgumentException($e->getMessage());
        }
    }

    public function recordRefundAsWaste(Order $order, ?User $user = null): void
    {
        if (StockMovement::query()
            ->where('reference_type', Order::class)
            ->where('reference_id', $order->id)
            ->where('type', 'waste')
            ->exists()) {
            return;
        }

        $refundAlreadyRecorded = StockMovement::query()
            ->where('reference_type', Order::class)
            ->where('reference_id', $order->id)
            ->where('type', 'refund')
            ->exists();

        $saleMovements = StockMovement::query()
            ->where('reference_type', Order::class)
            ->where('reference_id', $order->id)
            ->where('type', 'sale')
            ->get();

        if ($saleMovements->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($saleMovements, $order, $user, $refundAlreadyRecorded): void {
            foreach ($saleMovements as $movement) {
                $stockRow = $this->ingredients->stockAtBranch(
                    (int) $movement->ingredient_id,
                    $movement->branch_id,
                );

                if (! $stockRow) {
                    continue;
                }

                if (! $refundAlreadyRecorded) {
                    $this->recordMovement(
                        stock: $stockRow,
                        type: 'refund',
                        quantity: (float) $movement->quantity,
                        user: $user,
                        reference: $order,
                        branchId: $movement->branch_id,
                        notes: "Refund for order #{$order->id}",
                    );
                }

                $this->recordMovement(
                    stock: $stockRow->fresh() ?? $stockRow,
                    type: 'waste',
                    quantity: (float) $movement->quantity,
                    user: $user,
                    reference: $order,
                    branchId: $movement->branch_id,
                    notes: "Refunded prepared order #{$order->id}",
                );
            }
        });
    }

    /**
     * @param  array<int, array{purchase_order_item_id: int, received_quantity: float|int|string, unit_cost: float|int|string}>  $items
     */
    public function receivePurchaseOrder(PurchaseOrder $purchaseOrder, array $items, ?User $user = null): PurchaseOrder
    {
        DB::transaction(function () use ($purchaseOrder, $items, $user): void {
            $purchaseOrder = PurchaseOrder::query()
                ->lockForUpdate()
                ->with('items')
                ->findOrFail($purchaseOrder->id);

            if ($purchaseOrder->status !== 'ordered') {
                throw new InvalidArgumentException('Only ordered purchase orders can be received.');
            }

            $submitted = collect($items)->keyBy(
                fn (array $item): int => (int) $item['purchase_order_item_id'],
            );
            $expectedIds = $purchaseOrder->items->pluck('id')->map(fn ($id): int => (int) $id)->sort()->values();
            $submittedIds = $submitted->keys()->map(fn ($id): int => (int) $id)->sort()->values();

            if ($expectedIds->all() !== $submittedIds->all()) {
                throw new InvalidArgumentException('Received quantities must be provided for every purchase order item.');
            }

            $receivedTotal = 0.0;
            $receivedQuantity = 0.0;

            foreach ($purchaseOrder->items as $line) {
                /** @var array{received_quantity: float|int|string, unit_cost: float|int|string} $received */
                $received = $submitted->get($line->id);
                $quantity = (float) $received['received_quantity'];
                $unitCost = (float) $received['unit_cost'];
                $subtotal = round($quantity * $unitCost, 2);

                $line->update([
                    'received_quantity' => $quantity,
                    'received_unit_cost' => $unitCost,
                    'received_subtotal' => $subtotal,
                ]);

                $receivedQuantity += $quantity;
                $receivedTotal += $subtotal;
            }

            if ($receivedQuantity <= 0) {
                throw new InvalidArgumentException('At least one received quantity must be greater than zero.');
            }

            $purchaseOrder->update([
                'status' => 'received',
                'received_by_id' => $user?->id,
                'received_total' => round($receivedTotal, 2),
                'received_at' => now(),
            ]);
        });

        return $purchaseOrder->fresh(['items', 'supplier']);
    }

    public function completePurchaseOrder(PurchaseOrder $purchaseOrder, ?User $user = null): PurchaseOrder
    {
        DB::transaction(function () use ($purchaseOrder, $user): void {
            $purchaseOrder = PurchaseOrder::query()
                ->lockForUpdate()
                ->with('items.ingredient')
                ->findOrFail($purchaseOrder->id);

            if ($purchaseOrder->status !== 'received') {
                throw new InvalidArgumentException('Only received purchase orders can be completed.');
            }

            foreach ($purchaseOrder->items as $line) {
                $quantity = (float) $line->received_quantity;

                if ($quantity <= 0) {
                    continue;
                }

                $unitCost = (float) $line->received_unit_cost;
                $stockRow = $this->ingredients->stockAtBranch(
                    (int) $line->ingredient_id,
                    $purchaseOrder->branch_id,
                );

                if (! $stockRow) {
                    $stockRow = $this->ingredients->openAtBranch([
                        'ingredient_id' => $line->ingredient_id,
                        'branch_id' => $purchaseOrder->branch_id,
                        'current_stock' => 0,
                        'unit_cost' => $unitCost,
                    ]);
                }

                $this->recordMovement(
                    stock: $stockRow,
                    type: 'purchase',
                    quantity: $quantity,
                    user: $user,
                    unitCost: $unitCost,
                    reference: $purchaseOrder,
                    branchId: $purchaseOrder->branch_id,
                    notes: "PO #{$purchaseOrder->number}",
                );
            }

            $purchaseOrder->update([
                'status' => 'completed',
                'completed_by_id' => $user?->id,
                'completed_at' => now(),
            ]);
        });

        return $purchaseOrder->fresh(['items', 'supplier']);
    }

    /**
     * @return Collection<int, InventoryStock>
     */
    public function lowStockIngredients(?int $branchId = null): Collection
    {
        return InventoryStock::query()
            ->where('inventory_stocks.is_active', true)
            ->when($branchId, fn ($q, $id) => $q->where('inventory_stocks.branch_id', $id))
            ->whereColumn('inventory_stocks.current_stock', '<=', 'inventory_stocks.reorder_level')
            ->where('inventory_stocks.reorder_level', '>', 0)
            ->orderByName()
            ->get();
    }

    /**
     * A size uses its own recipe when it has one, otherwise the item's base
     * recipe (the rows without a size).
     *
     * @return Collection<int, Recipe>
     */
    public function effectiveRecipe(int $menuItemId, ?int $sizeId): Collection
    {
        if ($sizeId !== null) {
            $sized = $this->recipeRows($menuItemId, $sizeId);

            if ($sized->isNotEmpty()) {
                return $sized;
            }
        }

        return $this->recipeRows($menuItemId, null);
    }

    /**
     * @return Collection<int, Recipe>
     */
    private function recipeRows(int $menuItemId, ?int $sizeId): Collection
    {
        return Recipe::query()
            ->where('menu_item_id', $menuItemId)
            ->when(
                $sizeId === null,
                fn ($query) => $query->whereNull('menu_item_size_id'),
                fn ($query) => $query->where('menu_item_size_id', $sizeId),
            )
            ->with('ingredient')
            ->get()
            ->toBase();
    }

    /**
     * @return array{lines: array<int, array<string, mixed>>, total_cost: float, menu_price: float, profit_margin: float|null}
     */
    public function recipeCost(MenuItem $menuItem, ?MenuItemSize $size = null): array
    {
        $recipes = $this->effectiveRecipe($menuItem->id, $size?->id);
        $inheritsBase = $size !== null && $recipes->contains(fn (Recipe $recipe): bool => $recipe->menu_item_size_id === null);

        $lines = $recipes->map(fn (Recipe $recipe) => [
            'ingredient_id' => $recipe->ingredient_id,
            'name_ar' => $recipe->ingredient->name_ar,
            'quantity' => $recipe->quantity,
            'unit' => $recipe->ingredient->unit,
            'unit_cost' => $recipe->ingredient->default_cost,
            'line_cost' => $recipe->lineCost(),
        ])->values()->all();

        $totalCost = round($recipes->sum(fn (Recipe $r) => $r->lineCost()), 4);
        $menuPrice = (float) ($size->price ?? $menuItem->price);

        return [
            'menu_item_id' => $menuItem->id,
            'menu_item_size_id' => $size?->id,
            'name_ar' => $menuItem->nameWithSize($size),
            'inherits_base_recipe' => $inheritsBase,
            'lines' => $lines,
            'total_cost' => $totalCost,
            'menu_price' => $menuPrice,
            'profit_margin' => $menuPrice > 0
                ? round((($menuPrice - $totalCost) / $menuPrice) * 100, 2)
                : null,
        ];
    }

    /**
     * @param  array<int, array{ingredient_id: int, quantity: float}>  $lines
     */
    /**
     * Replace the base recipe, or one size's recipe when a size is given.
     * An empty size recipe makes that size fall back to the base recipe.
     *
     * @param  array<int, array{ingredient_id: int, quantity: float}>  $lines
     */
    public function syncRecipe(MenuItem $menuItem, array $lines, ?MenuItemSize $size = null): Collection
    {
        if ($size !== null && (int) $size->menu_item_id !== $menuItem->id) {
            throw new InvalidArgumentException('Size does not belong to this menu item.');
        }

        if ($size === null && $lines === []) {
            throw new InvalidArgumentException('A recipe needs at least one ingredient.');
        }

        Recipe::query()
            ->where('menu_item_id', $menuItem->id)
            ->when(
                $size === null,
                fn ($query) => $query->whereNull('menu_item_size_id'),
                fn ($query) => $query->where('menu_item_size_id', $size?->id),
            )
            ->delete();

        $created = collect();

        foreach ($lines as $line) {
            if (! Ingredient::query()->whereKey($line['ingredient_id'])->exists()) {
                throw new InvalidArgumentException('Ingredient not found.');
            }

            $created->push(Recipe::create([
                'menu_item_id' => $menuItem->id,
                'menu_item_size_id' => $size?->id,
                'ingredient_id' => $line['ingredient_id'],
                'quantity' => $line['quantity'],
            ]));
        }

        $this->syncMenuItemCostPrice($menuItem->fresh());

        return Recipe::query()
            ->with('ingredient')
            ->whereIn('id', $created->pluck('id'))
            ->get();
    }

    private function syncMenuItemCostPrice(MenuItem $menuItem): void
    {
        $menuItem->update(['cost_price' => $this->recipeTotal($this->recipeRows($menuItem->id, null))]);

        foreach ($menuItem->sizes()->get() as $size) {
            $recipes = $this->effectiveRecipe($menuItem->id, $size->id);

            if ($recipes->isNotEmpty()) {
                $size->update(['cost_price' => $this->recipeTotal($recipes)]);
            }
        }
    }

    /**
     * @param  Collection<int, Recipe>  $recipes
     */
    private function recipeTotal(Collection $recipes): float
    {
        return round($recipes->sum(fn (Recipe $recipe) => $recipe->lineCost()), 2);
    }

    private function refreshMenuItemsCostForIngredient(int $ingredientId): void
    {
        $menuItemIds = Recipe::query()
            ->where('ingredient_id', $ingredientId)
            ->distinct()
            ->pluck('menu_item_id');

        MenuItem::query()
            ->whereIn('id', $menuItemIds)
            ->get()
            ->each(fn (MenuItem $item) => $this->syncMenuItemCostPrice($item));
    }

    private function updateWeightedAverageCost(
        InventoryStock $stock,
        float $incomingQty,
        float $incomingCost,
        bool $syncIngredientDefault = true,
    ): void {
        $currentStock = (float) $stock->current_stock - $incomingQty;

        if ($currentStock <= 0) {
            $stock->update(['unit_cost' => $incomingCost]);
        } else {
            $currentValue = $currentStock * (float) $stock->unit_cost;
            $incomingValue = $incomingQty * $incomingCost;
            $newAverage = ($currentValue + $incomingValue) / ($currentStock + $incomingQty);

            $stock->update(['unit_cost' => round($newAverage, 4)]);
        }

        $stock->refresh();

        if (! $syncIngredientDefault) {
            return;
        }

        $ingredient = $stock->ingredient;

        if ($ingredient instanceof Ingredient) {
            $ingredient->update(['default_cost' => $stock->unit_cost]);
        }
    }
}
