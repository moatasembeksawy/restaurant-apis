<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Stock\Http\Controllers;

use App\Modules\Inventory\Stock\Http\Requests\IndexStockMovementRequest;
use App\Modules\Inventory\Stock\Http\Requests\StoreStockMovementRequest;
use App\Modules\Inventory\Stock\Http\Resources\InventoryStockResource;
use App\Modules\Inventory\Stock\Http\Resources\StockMovementResource;
use App\Modules\Inventory\Stock\Models\StockMovement;
use App\Modules\Inventory\Stock\Services\IngredientService;
use App\Modules\Inventory\Stock\Services\InventoryService;
use App\Modules\Inventory\Stock\Services\StockService;
use App\Shared\Support\Authorization\InventoryAccess;
use App\Shared\Support\Http\Resources\ApiResponse;
use App\Shared\Support\Http\Resources\DataResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use InvalidArgumentException;
use RuntimeException;

/**
 * @group Inventory — Stock Movements
 */
class StockMovementController extends Controller
{
    public function __construct(
        private readonly StockService $stock,
        private readonly IngredientService $ingredients,
        private readonly InventoryService $inventories,
    ) {}

    public function index(IndexStockMovementRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $movements = StockMovement::query()
            ->with(['ingredient', 'user:id,name', 'inventory:id,name,name_ar,branch_id']);
        InventoryAccess::constrain(
            $movements,
            $request->user(),
            isset($validated['inventory_id']) ? (int) $validated['inventory_id'] : null,
        );

        $movements = $movements
            ->when($validated['branch_id'] ?? null, fn ($q, $id) => $q->where('branch_id', $id))
            ->when($validated['ingredient_id'] ?? null, fn ($q, $id) => $q->where('ingredient_id', $id))
            ->when($validated['type'] ?? null, fn ($q, $type) => $q->where('type', $type))
            ->orderByDesc('created_at')
            ->paginate((int) ($validated['per_page'] ?? 50));

        return ApiResponse::paginated($movements, StockMovementResource::class);
    }

    public function store(StoreStockMovementRequest $request): JsonResponse
    {
        $validated = $request->validated();

        if ($validated['type'] === 'waste' && ! app('tenant')->hasFeature('waste_log')) {
            return ApiResponse::error('Waste logging requires Pro plan.', 'FEATURE_NOT_AVAILABLE', 402);
        }

        try {
            $inventoryId = $this->inventories->resolveId(
                $validated['inventory_id'] ?? null,
                $validated['branch_id'] ?? $request->user()?->branch_id,
            );
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 'INVENTORY_ERROR', 422);
        }

        if ($inventoryId === null) {
            return ApiResponse::error('inventory_id is required.', 'INVENTORY_ERROR', 422);
        }

        InventoryAccess::assertCanAccess($request->user(), $inventoryId);

        $stockRow = $this->ingredients->stockIn((int) $validated['ingredient_id'], $inventoryId);

        if (! $stockRow) {
            return ApiResponse::error('Ingredient is not stocked in this inventory.', 'STOCK_ERROR', 422);
        }

        try {
            $movement = $this->stock->recordMovement(
                stock: $stockRow,
                type: $validated['type'],
                quantity: (float) $validated['quantity'],
                user: $request->user(),
                unitCost: isset($validated['unit_cost']) ? (float) $validated['unit_cost'] : null,
                notes: $validated['notes'] ?? null,
                adjustmentDirection: $validated['direction'] ?? 'in',
            );

            return ApiResponse::created(new DataResource([
                'movement' => (new StockMovementResource($movement))->resolve($request),
                'ingredient' => (new InventoryStockResource($stockRow->fresh('ingredient')))->resolve($request),
            ]), 'Movement recorded.');
        } catch (InvalidArgumentException|RuntimeException $e) {
            return ApiResponse::error($e->getMessage(), 'STOCK_ERROR', 422);
        }
    }
}
