<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Stock\Http\Controllers;

use App\Modules\Inventory\Stock\Http\Requests\IndexInventoryRequest;
use App\Modules\Inventory\Stock\Http\Requests\StoreInventoryRequest;
use App\Modules\Inventory\Stock\Http\Requests\SyncInventoryUsersRequest;
use App\Modules\Inventory\Stock\Http\Requests\UpdateInventoryRequest;
use App\Modules\Inventory\Stock\Http\Resources\InventoryResource;
use App\Modules\Inventory\Stock\Models\Inventory;
use App\Modules\Inventory\Stock\Services\InventoryService;
use App\Shared\Support\Authorization\InventoryAccess;
use App\Shared\Support\Http\Resources\ApiResponse;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use InvalidArgumentException;

/**
 * @group Inventory — Inventories
 *
 * Stock locations. An inventory can belong to a branch or stand alone (warehouse, central kitchen).
 * A branch deducts sales from its linked `sales_inventory_id`.
 */
class InventoryController extends Controller
{
    public function __construct(private readonly InventoryService $inventories) {}

    public function index(IndexInventoryRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $query = Inventory::query()
            ->with(['branch:id,name,name_ar', 'salesBranches:id,name,name_ar,sales_inventory_id']);
        InventoryAccess::constrain($query, $request->user(), null, 'inventories.id');

        $items = $query
            ->when($validated['active'] ?? null, fn ($q) => $q->where('is_active', true))
            ->when(isset($validated['standalone']), fn ($q) => $validated['standalone']
                ? $q->whereNull('branch_id')
                : $q->whereNotNull('branch_id'))
            ->orderBy('name')
            ->get();

        return ApiResponse::success(InventoryResource::collection($items));
    }

    public function store(StoreInventoryRequest $request): JsonResponse
    {
        $this->authorizeManagement($request);

        return $this->respond(
            fn () => $this->inventories->create($request->validated()),
            'Inventory created.',
            201,
        );
    }

    public function show(Inventory $inventory): JsonResponse
    {
        return ApiResponse::success(new InventoryResource($this->inventories->present($inventory)));
    }

    public function update(UpdateInventoryRequest $request, Inventory $inventory): JsonResponse
    {
        $this->authorizeManagement($request);

        return $this->respond(
            fn () => $this->inventories->update($inventory, $request->validated()),
            'Inventory updated.',
        );
    }

    public function deactivate(Request $request, Inventory $inventory): JsonResponse
    {
        $this->authorizeManagement($request);

        return $this->respond(fn () => $this->inventories->deactivate($inventory), 'Inventory deactivated.');
    }

    public function activate(Request $request, Inventory $inventory): JsonResponse
    {
        $this->authorizeManagement($request);

        return $this->respond(fn () => $this->inventories->activate($inventory), 'Inventory activated.');
    }

    public function syncUsers(SyncInventoryUsersRequest $request, Inventory $inventory): JsonResponse
    {
        $this->authorizeManagement($request);

        return $this->respond(
            fn () => $this->inventories->syncUsers($inventory, array_map('intval', $request->validated('user_ids'))),
            'Inventory users updated.',
        );
    }

    private function authorizeManagement(Request $request): void
    {
        if (! in_array($request->user()?->role, InventoryAccess::ALL_INVENTORY_ROLES, true)) {
            throw new HttpResponseException(
                ApiResponse::error('Only owners or managers can manage inventories.', 'FORBIDDEN', 403),
            );
        }
    }

    private function respond(callable $action, string $message, int $status = 200): JsonResponse
    {
        try {
            $inventory = $action();
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 'INVENTORY_ERROR', 422);
        }

        $resource = new InventoryResource($inventory);

        return $status === 201
            ? ApiResponse::created($resource, $message)
            : ApiResponse::success($resource, $message);
    }
}
