<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Stock\Services;

use App\Models\User;
use App\Modules\Inventory\Stock\Models\Inventory;
use App\Modules\Inventory\Stock\Models\InventoryStock;
use App\Modules\Inventory\Stock\Models\StockCount;
use App\Modules\Inventory\Stock\Models\StockTransfer;
use App\Modules\Inventory\Suppliers\Models\PurchaseOrder;
use App\Modules\Tenant\Models\Branch;
use App\Modules\Tenant\Subscription\Services\PlanLimitService;
use App\Shared\Support\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class InventoryService
{
    public function __construct(
        private readonly PlanLimitService $planLimits,
        private readonly IngredientService $ingredients,
    ) {}

    /**
     * @param  array{name: string, name_ar?: string|null, code?: string|null, branch_id?: int|null, allow_negative_stock?: bool}  $data
     */
    public function create(array $data): Inventory
    {
        $this->planLimits->check('inventories');

        if (isset($data['branch_id'])) {
            $this->assertBranch((int) $data['branch_id']);
        }

        $this->assertCodeAvailable($data['code'] ?? null);

        $inventory = Inventory::create([
            'name' => $data['name'],
            'name_ar' => $data['name_ar'] ?? null,
            'code' => $data['code'] ?? null,
            'branch_id' => $data['branch_id'] ?? null,
            'allow_negative_stock' => $data['allow_negative_stock'] ?? true,
            'is_active' => true,
        ]);

        $this->ingredients->ensureVisible(inventoryId: (int) $inventory->id);

        AuditLogger::log('inventory.created', $inventory, ['branch_id' => $inventory->branch_id]);

        return $this->present($inventory);
    }

    /**
     * Every new branch starts with its own inventory linked for sales; it can be unlinked later.
     */
    public function createForBranch(Branch $branch): Inventory
    {
        $inventory = Inventory::query()
            ->withoutGlobalScopes()
            ->where('tenant_id', $branch->tenant_id)
            ->where('branch_id', $branch->id)
            ->first();

        $inventory ??= Inventory::create([
            'tenant_id' => $branch->tenant_id,
            'branch_id' => $branch->id,
            'name' => $branch->name,
            'name_ar' => $branch->name_ar,
            'allow_negative_stock' => true,
            'is_active' => true,
        ]);

        if ($branch->sales_inventory_id === null) {
            $branch->sales_inventory_id = $inventory->id;
            $branch->saveQuietly();
        }

        return $inventory;
    }

    /**
     * @param  array{name?: string, name_ar?: string|null, code?: string|null, branch_id?: int|null, allow_negative_stock?: bool}  $changes
     */
    public function update(Inventory $inventory, array $changes): Inventory
    {
        if (array_key_exists('branch_id', $changes) && $changes['branch_id'] !== null) {
            $this->assertBranch((int) $changes['branch_id']);
        }

        if (array_key_exists('code', $changes)) {
            $this->assertCodeAvailable($changes['code'], (int) $inventory->id);
        }

        $inventory->update(array_intersect_key($changes, array_flip([
            'name', 'name_ar', 'code', 'branch_id', 'allow_negative_stock',
        ])));

        AuditLogger::log('inventory.updated', $inventory, ['changes' => array_keys($changes)]);

        return $this->present($inventory);
    }

    public function deactivate(Inventory $inventory): Inventory
    {
        if (! $inventory->is_active) {
            return $this->present($inventory);
        }

        $reason = match (true) {
            Branch::query()->where('sales_inventory_id', $inventory->id)->exists() => 'A branch still sells from this inventory. Unlink it first.',
            InventoryStock::query()->where('inventory_id', $inventory->id)->where('current_stock', '!=', 0)->exists() => 'This inventory still holds stock. Transfer or adjust it to zero first.',
            StockTransfer::query()
                ->where(fn ($q) => $q->where('from_inventory_id', $inventory->id)->orWhere('to_inventory_id', $inventory->id))
                ->whereNotIn('status', [StockTransfer::STATUS_COMPLETED, StockTransfer::STATUS_CANCELLED])
                ->exists() => 'This inventory has open transfers.',
            StockCount::query()->where('inventory_id', $inventory->id)->where('status', 'draft')->exists() => 'This inventory has a draft stock count.',
            PurchaseOrder::query()->where('inventory_id', $inventory->id)->whereIn('status', ['draft', 'ordered', 'received'])->exists() => 'This inventory has open purchase orders.',
            default => null,
        };

        if ($reason !== null) {
            throw new InvalidArgumentException($reason);
        }

        $inventory->update(['is_active' => false]);

        AuditLogger::log('inventory.deactivated', $inventory);

        return $this->present($inventory);
    }

    public function activate(Inventory $inventory): Inventory
    {
        if (! $inventory->is_active) {
            $this->planLimits->check('inventories');
            $inventory->update(['is_active' => true]);
            AuditLogger::log('inventory.activated', $inventory);
        }

        return $this->present($inventory);
    }

    /**
     * @param  list<int>  $userIds
     */
    public function syncUsers(Inventory $inventory, array $userIds): Inventory
    {
        $valid = User::query()->whereIn('id', $userIds)->pluck('id')->all();

        if (count($valid) !== count(array_unique($userIds))) {
            throw new InvalidArgumentException('One or more users were not found.');
        }

        DB::transaction(fn () => $inventory->users()->sync($valid));

        AuditLogger::log('inventory.users_synced', $inventory, ['user_ids' => $valid]);

        return $this->present($inventory);
    }

    public function linkBranch(Branch $branch, ?int $inventoryId): Branch
    {
        if ($inventoryId !== null) {
            $this->activeOrFail($inventoryId);
        }

        $branch->update(['sales_inventory_id' => $inventoryId]);

        AuditLogger::log('branch.sales_inventory_linked', $branch, ['sales_inventory_id' => $inventoryId]);

        return $branch;
    }

    /**
     * Accept either an inventory id or, for older clients, a branch id that maps to its sales inventory.
     */
    public function resolveId(int|string|null $inventoryId, int|string|null $branchId = null): ?int
    {
        if (filled($inventoryId)) {
            return (int) $inventoryId;
        }

        if (! filled($branchId)) {
            return null;
        }

        $branch = Branch::query()->find((int) $branchId);

        if (! $branch instanceof Branch) {
            throw new InvalidArgumentException('Invalid branch for this tenant.');
        }

        if ($branch->sales_inventory_id === null) {
            throw new InvalidArgumentException('This branch is not linked to an inventory.');
        }

        return (int) $branch->sales_inventory_id;
    }

    public function salesInventoryIdFor(int $branchId): ?int
    {
        $id = Branch::query()->whereKey($branchId)->value('sales_inventory_id');

        return $id !== null ? (int) $id : null;
    }

    public function activeOrFail(int $inventoryId): Inventory
    {
        $inventory = Inventory::query()->find($inventoryId);

        if (! $inventory instanceof Inventory) {
            throw new InvalidArgumentException('Invalid inventory for this tenant.');
        }

        if (! $inventory->is_active) {
            throw new InvalidArgumentException('This inventory is inactive.');
        }

        return $inventory;
    }

    public function present(Inventory $inventory): Inventory
    {
        return $inventory->load([
            'branch:id,name,name_ar',
            'salesBranches:id,name,name_ar,sales_inventory_id',
            'users:id,name,role',
        ]);
    }

    private function assertCodeAvailable(?string $code, ?int $ignoreId = null): void
    {
        if ($code === null || $code === '') {
            return;
        }

        $taken = Inventory::query()
            ->where('code', $code)
            ->when($ignoreId, fn ($q, $id) => $q->whereKeyNot($id))
            ->exists();

        if ($taken) {
            throw new InvalidArgumentException('This inventory code is already used.');
        }
    }

    private function assertBranch(int $branchId): void
    {
        if (! Branch::query()->whereKey($branchId)->exists()) {
            throw new InvalidArgumentException('Invalid branch for this tenant.');
        }
    }
}
