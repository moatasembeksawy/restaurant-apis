<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Stock\Http\Controllers;

use App\Models\User;
use App\Modules\Inventory\Stock\Http\Requests\IndexIngredientRequest;
use App\Modules\Inventory\Stock\Http\Requests\StoreIngredientRequest;
use App\Modules\Inventory\Stock\Http\Requests\UpdateIngredientRequest;
use App\Modules\Inventory\Stock\Http\Resources\IngredientResource;
use App\Modules\Inventory\Stock\Models\Ingredient;
use App\Modules\Inventory\Stock\Services\IngredientService;
use App\Modules\Inventory\Stock\Services\InventoryService;
use App\Shared\Support\Authorization\InventoryAccess;
use App\Shared\Support\Http\Resources\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use InvalidArgumentException;

/**
 * @group Inventory — Ingredients
 */
class IngredientController extends Controller
{
    public function __construct(
        private readonly IngredientService $ingredients,
        private readonly InventoryService $inventories,
    ) {}

    public function index(IndexIngredientRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $user = $request->user();

        if ($user instanceof User) {
            try {
                $inventoryId = $this->inventories->resolveId($validated['inventory_id'] ?? null, $validated['branch_id'] ?? null);
            } catch (InvalidArgumentException $e) {
                return ApiResponse::error($e->getMessage(), 'INVENTORY_ERROR', 422);
            }

            if ($inventoryId !== null) {
                InventoryAccess::assertCanAccess($user, $inventoryId);
            }

            $this->ingredients->ensureVisible(inventoryId: $inventoryId);
        }

        $items = Ingredient::query()
            ->with([
                'stocks' => fn ($q) => $q->orderBy('inventory_id')->with('inventory:id,name,name_ar,branch_id'),
            ])
            ->when($validated['active'] ?? null, fn ($q) => $q->where('is_active', true))
            ->orderBy('name_ar')
            ->paginate((int) ($validated['per_page'] ?? 50));

        return ApiResponse::paginated($items, IngredientResource::class);
    }

    public function store(StoreIngredientRequest $request): JsonResponse
    {
        $validated = $request->validated();

        try {
            $inventoryId = $this->inventories->resolveId($validated['inventory_id'] ?? null, $validated['branch_id'] ?? null);

            if ($inventoryId !== null) {
                InventoryAccess::assertCanAccess($request->user(), $inventoryId);
                $stock = $this->ingredients->openIn([...$validated, 'inventory_id' => $inventoryId]);
                $ingredient = $stock->ingredient()->with([
                    'stocks' => fn ($q) => $q->orderBy('inventory_id')->with('inventory:id,name,name_ar,branch_id'),
                ])->firstOrFail();
            } else {
                $ingredient = $this->ingredients->findOrCreate(
                    ingredientId: isset($validated['ingredient_id']) ? (int) $validated['ingredient_id'] : null,
                    nameAr: $validated['name_ar'] ?? null,
                    nameEn: $validated['name_en'] ?? null,
                    unit: $validated['unit'] ?? null,
                    defaultCost: isset($validated['default_cost'])
                        ? (float) $validated['default_cost']
                        : (isset($validated['unit_cost']) ? (float) $validated['unit_cost'] : null),
                );
                $this->ingredients->ensureVisible($ingredient);
                $ingredient->load([
                    'stocks' => fn ($q) => $q->orderBy('inventory_id')->with('inventory:id,name,name_ar,branch_id'),
                ]);
            }
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 'INGREDIENT_ERROR', 422);
        }

        return ApiResponse::created(new IngredientResource($ingredient), 'Ingredient created.');
    }

    public function show(Ingredient $ingredient): JsonResponse
    {
        $this->ingredients->ensureVisible($ingredient);
        $ingredient->load([
            'stocks' => fn ($q) => $q->orderBy('inventory_id')->with('inventory:id,name,name_ar,branch_id'),
        ]);

        return ApiResponse::success(new IngredientResource($ingredient));
    }

    public function update(UpdateIngredientRequest $request, Ingredient $ingredient): JsonResponse
    {
        $ingredient = $this->ingredients->updateMaster($ingredient, $request->validated());
        $ingredient->load([
            'stocks' => fn ($q) => $q->orderBy('inventory_id')->with('inventory:id,name,name_ar,branch_id'),
        ]);

        return ApiResponse::success(new IngredientResource($ingredient), 'Ingredient updated.');
    }
}
