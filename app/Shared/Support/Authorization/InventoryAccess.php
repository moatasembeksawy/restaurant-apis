<?php

declare(strict_types=1);

namespace App\Shared\Support\Authorization;

use App\Models\User;
use App\Modules\Inventory\Stock\Models\Inventory;
use App\Modules\Tenant\Models\Branch;
use Illuminate\Database\Eloquent\Builder;

final class InventoryAccess
{
    /** @var list<string> */
    public const ALL_INVENTORY_ROLES = ['owner', 'manager'];

    /**
     * @return list<int>|null Null means every inventory in the tenant.
     */
    public static function accessibleIds(User $user): ?array
    {
        if (in_array($user->role, self::ALL_INVENTORY_ROLES, true)) {
            return null;
        }

        $assigned = $user->inventories()->pluck('inventories.id')->map(fn ($id): int => (int) $id)->all();

        if ($user->role === 'storekeeper' && $assigned === []) {
            return null;
        }

        $ids = $assigned;

        if ($user->branch_id !== null) {
            $branchId = (int) $user->branch_id;

            $owned = Inventory::query()->where('branch_id', $branchId)->pluck('id')->map(fn ($id): int => (int) $id)->all();
            $sales = Branch::query()->whereKey($branchId)->value('sales_inventory_id');

            $ids = [...$ids, ...$owned];

            if ($sales !== null) {
                $ids[] = (int) $sales;
            }
        }

        return array_values(array_unique($ids));
    }

    public static function canAccess(?User $user, int $inventoryId): bool
    {
        if ($user === null) {
            return false;
        }

        $ids = self::accessibleIds($user);

        return $ids === null || in_array($inventoryId, $ids, true);
    }

    public static function assertCanAccess(User $user, int $inventoryId): void
    {
        if (! Inventory::query()->whereKey($inventoryId)->exists() || ! self::canAccess($user, $inventoryId)) {
            throw new InventoryAccessDeniedException;
        }
    }

    /**
     * Limit a query to one requested inventory, or to everything the user may see.
     */
    public static function constrain(
        Builder $query,
        User $user,
        ?int $requestedInventoryId = null,
        string $column = 'inventory_id',
    ): Builder {
        if ($requestedInventoryId !== null) {
            self::assertCanAccess($user, $requestedInventoryId);

            return $query->where($column, $requestedInventoryId);
        }

        $ids = self::accessibleIds($user);

        return $ids === null ? $query : $query->whereIn($column, $ids);
    }
}
