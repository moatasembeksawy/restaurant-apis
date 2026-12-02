<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Stock\Http\Controllers;

use App\Modules\Inventory\Stock\Http\Requests\IndexInventoryStockRequest;
use App\Modules\Inventory\Stock\Http\Requests\LowStockIngredientRequest;
use App\Modules\Inventory\Stock\Http\Requests\StoreInventoryStockRequest;
use App\Modules\Inventory\Stock\Http\Requests\UpdateInventoryStockRequest;
use App\Modules\Inventory\Stock\Http\Resources\InventoryStockResource;
use App\Modules\Inventory\Stock\Models\InventoryStock;
use App\Modules\Inventory\Stock\Services\IngredientService;
use App\Modules\Inventory\Stock\Services\InventoryService;
use App\Modules\Inventory\Stock\Services\StockService;
use App\Shared\Support\Authorization\InventoryAccess;
use App\Shared\Support\Http\Resources\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use InvalidArgumentException;

/**
 * @group Inventory — Stock
 */
class InventoryStockController extends Controller
{
    public function __construct(
        private readonly StockService $stock,
        private readonly IngredientService $ingredients,
        private readonly InventoryService $inventories,
    ) {}

    public function index(IndexInventoryStockRequest $request): JsonResponse
    {
        $validated = $request->validated();

        try {
            $inventoryId = $this->inventories->resolveId($validated['inventory_id'] ?? null, $validated['branch_id'] ?? null);
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 'INVENTORY_ERROR', 422);
        }

        if ($inventoryId !== null) {
            InventoryAccess::assertCanAccess($request->user(), $inventoryId);
        }

        $this->ingredients->ensureVisible(inventoryId: $inventoryId);

        $rows = InventoryStock::query()
            ->with(['ingredient:id,sku,name_ar,name_en,unit', 'inventory:id,name,name_ar,branch_id']);
        InventoryAccess::constrain($rows, $request->user(), $inventoryId, 'inventory_stocks.inventory_id');

        $rows = $rows
            ->when($validated['ingredient_id'] ?? null, fn ($q, $id) => $q->where('inventory_stocks.ingredient_id', $id))
            ->when($validated['active'] ?? null, fn ($q) => $q->where('inventory_stocks.is_active', true))
            ->orderByName()
            ->paginate((int) ($validated['per_page'] ?? 50));

        return ApiResponse::paginated($rows, InventoryStockResource::class);
    }

    public function store(StoreInventoryStockRequest $request): JsonResponse
    {
        $validated = $request->validated();

        try {
            $inventoryId = (int) $this->inventories->resolveId($validated['inventory_id'] ?? null, $validated['branch_id'] ?? null);
            InventoryAccess::assertCanAccess($request->user(), $inventoryId);
            $stock = $this->ingredients->openIn([...$validated, 'inventory_id' => $inventoryId]);
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 'INGREDIENT_ERROR', 422);
        }

        return ApiResponse::created(
            new InventoryStockResource($stock->load(['ingredient', 'inventory:id,name,name_ar,branch_id'])),
            'Stock opened in inventory.',
        );
    }

    public function show(InventoryStock $stock): JsonResponse
    {
        return ApiResponse::success(new InventoryStockResource($stock->load(['inventory:id,name,name_ar,branch_id', 'ingredient'])));
    }

    public function update(UpdateInventoryStockRequest $request, InventoryStock $stock): JsonResponse
    {
        $stock = $this->ingredients->updateStock($stock, $request->validated());

        return ApiResponse::success(new InventoryStockResource($stock), 'Stock updated.');
    }

    public function lowStock(LowStockIngredientRequest $request): JsonResponse
    {
        $validated = $request->validated();

        try {
            $inventoryId = $this->inventories->resolveId($validated['inventory_id'] ?? null, $validated['branch_id'] ?? null);
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 'INVENTORY_ERROR', 422);
        }

        if ($inventoryId !== null) {
            InventoryAccess::assertCanAccess($request->user(), $inventoryId);
        }

        $items = $this->stock->lowStockIngredients(
            inventoryIds: $inventoryId !== null ? [$inventoryId] : InventoryAccess::accessibleIds($request->user()),
        );

        return ApiResponse::success(InventoryStockResource::collection($items));
    }
}
