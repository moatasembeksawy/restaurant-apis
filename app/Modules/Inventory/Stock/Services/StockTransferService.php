<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Stock\Services;

use App\Models\User;
use App\Modules\Inventory\Stock\Models\InventoryStock;
use App\Modules\Inventory\Stock\Models\StockMovement;
use App\Modules\Inventory\Stock\Models\StockTransfer;
use App\Modules\Inventory\Stock\Models\StockTransferItem;
use App\Shared\Support\Audit\AuditLogger;
use App\Shared\Support\Authorization\InventoryAccess;
use App\Shared\Support\Authorization\InventoryAccessDeniedException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class StockTransferService
{
    public function __construct(
        private readonly StockService $stock,
        private readonly IngredientService $ingredients,
        private readonly InventoryService $inventories,
    ) {}

    /**
     * @param  list<int>|null  $inventoryIds  Null means every inventory.
     * @return Collection<int, StockTransfer>
     */
    public function list(?array $inventoryIds = null, int $limit = 50, ?string $status = null): Collection
    {
        return StockTransfer::query()
            ->with($this->relations())
            ->when($inventoryIds !== null, fn ($q) => $q->where(function ($query) use ($inventoryIds): void {
                $query->whereIn('from_inventory_id', $inventoryIds)->orWhereIn('to_inventory_id', $inventoryIds);
            }))
            ->when($status, fn ($q, $value) => $q->where('status', $value))
            ->latest()
            ->limit($limit)
            ->get();
    }

    public function present(StockTransfer $transfer): StockTransfer
    {
        return $transfer->load($this->relations());
    }

    /**
     * @param  list<array{ingredient_id: int, quantity: float|int|string}>  $items
     */
    public function requestTransfer(
        int $fromInventoryId,
        int $toInventoryId,
        array $items,
        User $user,
        ?string $notes = null,
    ): StockTransfer {
        InventoryAccess::assertCanAccess($user, $toInventoryId);

        return $this->createTransfer($fromInventoryId, $toInventoryId, $items, $user, $notes);
    }

    /**
     * Push stock out of an inventory in one step (request, prepare, send). The destination
     * still confirms receipt. Used when the source starts the movement, e.g. business-day returns.
     *
     * @param  list<array{ingredient_id: int, quantity: float|int|string}>  $items
     */
    public function dispatchReturn(
        int $fromInventoryId,
        int $toInventoryId,
        array $items,
        User $user,
        ?string $notes = null,
        ?int $businessDayId = null,
    ): StockTransfer {
        InventoryAccess::assertCanAccess($user, $fromInventoryId);

        return DB::transaction(function () use ($fromInventoryId, $toInventoryId, $items, $user, $notes, $businessDayId): StockTransfer {
            $transfer = $this->createTransfer($fromInventoryId, $toInventoryId, $items, $user, $notes, $businessDayId);

            return $this->send($this->prepare($transfer, $user), $user);
        });
    }

    /**
     * @param  list<array{ingredient_id: int, quantity: float|int|string}>  $items
     */
    private function createTransfer(
        int $fromInventoryId,
        int $toInventoryId,
        array $items,
        User $user,
        ?string $notes = null,
        ?int $businessDayId = null,
    ): StockTransfer {
        if ($fromInventoryId === $toInventoryId) {
            throw new InvalidArgumentException('Source and destination inventories must differ.');
        }

        if ($items === []) {
            throw new InvalidArgumentException('Add at least one transfer line.');
        }

        $this->inventories->activeOrFail($fromInventoryId);
        $this->inventories->activeOrFail($toInventoryId);
        $this->assertUniqueIngredients($items);

        return DB::transaction(function () use ($fromInventoryId, $toInventoryId, $items, $user, $notes, $businessDayId): StockTransfer {
            foreach ($items as $line) {
                $quantity = round((float) $line['quantity'], 4);

                if ($quantity <= 0) {
                    throw new InvalidArgumentException('Quantity must be greater than zero.');
                }

                $source = $this->ingredients->stockIn((int) $line['ingredient_id'], $fromInventoryId);

                if (! $source) {
                    throw new InvalidArgumentException('Ingredient is not stocked in the source inventory.');
                }
            }

            $transfer = StockTransfer::create([
                'from_inventory_id' => $fromInventoryId,
                'to_inventory_id' => $toInventoryId,
                'business_day_id' => $businessDayId,
                'user_id' => $user->id,
                'status' => StockTransfer::STATUS_PENDING,
                'notes' => $notes,
            ]);

            foreach ($items as $line) {
                StockTransferItem::create([
                    'stock_transfer_id' => $transfer->id,
                    'ingredient_id' => (int) $line['ingredient_id'],
                    'quantity' => round((float) $line['quantity'], 4),
                ]);
            }

            AuditLogger::log('inventory.transfer.requested', $transfer, [
                'from_inventory_id' => $fromInventoryId,
                'to_inventory_id' => $toInventoryId,
                'lines' => count($items),
            ]);

            return $this->present($transfer);
        });
    }

    public function prepare(StockTransfer $transfer, User $user): StockTransfer
    {
        InventoryAccess::assertCanAccess($user, (int) $transfer->from_inventory_id);

        return DB::transaction(function () use ($transfer, $user): StockTransfer {
            $transfer = $this->lock($transfer);

            if ($transfer->status !== StockTransfer::STATUS_PENDING) {
                throw new InvalidArgumentException('Only a pending issue voucher can be prepared.');
            }

            $transfer->update([
                'status' => StockTransfer::STATUS_PREPARING,
                'prepared_by_id' => $user->id,
                'prepared_at' => now(),
            ]);

            AuditLogger::log('inventory.transfer.prepared', $transfer, [
                'from_inventory_id' => $transfer->from_inventory_id,
                'to_inventory_id' => $transfer->to_inventory_id,
            ]);

            return $this->present($transfer);
        });
    }

    /**
     * @param  list<array{ingredient_id: int, quantity: float|int|string}>|null  $lines
     */
    public function send(StockTransfer $transfer, User $user, ?array $lines = null): StockTransfer
    {
        InventoryAccess::assertCanAccess($user, (int) $transfer->from_inventory_id);

        return DB::transaction(function () use ($transfer, $user, $lines): StockTransfer {
            $transfer = $this->lock($transfer);

            if ($transfer->status !== StockTransfer::STATUS_PREPARING || $this->hasMovement($transfer, 'transfer_out')) {
                throw new InvalidArgumentException('The warehouse must prepare this request before sending it.');
            }

            $quantities = $this->resolveQuantities($transfer, $lines, 'quantity', 'Sent quantity cannot exceed the requested quantity.');

            if (round(array_sum($quantities), 4) <= 0) {
                throw new InvalidArgumentException('Send at least one ingredient, or cancel the request.');
            }

            foreach ($transfer->items->sortBy('ingredient_id') as $item) {
                $sentQty = $quantities[(int) $item->ingredient_id];
                $source = $this->ingredients->stockIn((int) $item->ingredient_id, (int) $transfer->from_inventory_id);

                if (! $source) {
                    throw new InvalidArgumentException('Ingredient is not stocked in the source inventory.');
                }

                if ($sentQty > 0) {
                    $this->move(
                        stock: $source,
                        type: 'transfer_out',
                        quantity: $sentQty,
                        user: $user,
                        notes: $transfer->notes ?? "Transfer to inventory #{$transfer->to_inventory_id}",
                        transfer: $transfer,
                    );
                }

                $item->update([
                    'sent_quantity' => $sentQty,
                    'unit_cost' => $source->unit_cost,
                ]);
            }

            $transfer->update([
                'status' => StockTransfer::STATUS_IN_TRANSIT,
                'sent_by_id' => $user->id,
                'sent_at' => now(),
            ]);

            AuditLogger::log('inventory.transfer.sent', $transfer, [
                'from_inventory_id' => $transfer->from_inventory_id,
                'to_inventory_id' => $transfer->to_inventory_id,
            ]);

            return $this->present($transfer);
        });
    }

    /**
     * @param  list<array{ingredient_id: int, quantity: float|int|string}>|null  $lines
     */
    public function receive(StockTransfer $transfer, User $user, ?array $lines = null): StockTransfer
    {
        InventoryAccess::assertCanAccess($user, (int) $transfer->to_inventory_id);

        return DB::transaction(function () use ($transfer, $user, $lines): StockTransfer {
            $transfer = $this->lock($transfer);

            if ($transfer->status !== StockTransfer::STATUS_IN_TRANSIT || $this->hasMovement($transfer, 'transfer_in')) {
                throw new InvalidArgumentException('Only a sent transfer can be received.');
            }

            $quantities = $this->resolveQuantities($transfer, $lines, 'sent_quantity', 'Received quantity cannot exceed the sent quantity.');

            foreach ($transfer->items->sortBy('ingredient_id') as $item) {
                $receivedQty = $quantities[(int) $item->ingredient_id];
                $unitCost = $item->unit_cost !== null ? (float) $item->unit_cost : null;

                if ($receivedQty > 0) {
                    $target = $this->ingredients->stockInOrOpen((int) $item->ingredient_id, (int) $transfer->to_inventory_id, $unitCost);

                    $this->move(
                        stock: $target,
                        type: 'transfer_in',
                        quantity: $receivedQty,
                        user: $user,
                        unitCost: $unitCost,
                        notes: $transfer->notes ?? "Transfer from inventory #{$transfer->from_inventory_id}",
                        transfer: $transfer,
                    );
                }

                $item->update(['received_quantity' => $receivedQty]);
            }

            $transfer->update([
                'status' => StockTransfer::STATUS_COMPLETED,
                'received_by_id' => $user->id,
                'received_at' => now(),
            ]);

            AuditLogger::log('inventory.transfer.received', $transfer, [
                'from_inventory_id' => $transfer->from_inventory_id,
                'to_inventory_id' => $transfer->to_inventory_id,
            ]);

            return $this->present($transfer);
        });
    }

    public function cancel(StockTransfer $transfer, User $user, ?string $reason = null): StockTransfer
    {
        $fromInventoryId = (int) $transfer->from_inventory_id;
        $toInventoryId = (int) $transfer->to_inventory_id;

        if (! InventoryAccess::canAccess($user, $fromInventoryId) && ! InventoryAccess::canAccess($user, $toInventoryId)) {
            throw new InventoryAccessDeniedException;
        }

        return DB::transaction(function () use ($transfer, $user, $reason, $toInventoryId): StockTransfer {
            $transfer = $this->lock($transfer);

            if (in_array($transfer->status, [StockTransfer::STATUS_COMPLETED, StockTransfer::STATUS_CANCELLED], true)) {
                throw new InvalidArgumentException('This issue voucher can no longer be cancelled.');
            }

            $previousStatus = $transfer->status;

            if ($previousStatus === StockTransfer::STATUS_IN_TRANSIT) {
                InventoryAccess::assertCanAccess($user, $toInventoryId);
                $this->returnDispatchedStock($transfer, $user, $reason);
            }

            $transfer->update([
                'status' => StockTransfer::STATUS_CANCELLED,
                'cancelled_by_id' => $user->id,
                'cancelled_at' => now(),
                'cancel_reason' => $reason,
            ]);

            AuditLogger::log('inventory.transfer.cancelled', $transfer, [
                'from_inventory_id' => $transfer->from_inventory_id,
                'to_inventory_id' => $transfer->to_inventory_id,
                'status_was' => $previousStatus,
            ]);

            return $this->present($transfer);
        });
    }

    private function lock(StockTransfer $transfer): StockTransfer
    {
        $locked = StockTransfer::query()->lockForUpdate()->findOrFail($transfer->id);
        $locked->load(['items' => fn ($query) => $query->orderBy('ingredient_id')]);

        return $locked;
    }

    private function hasMovement(StockTransfer $transfer, string $type): bool
    {
        return StockMovement::query()
            ->where('reference_type', StockTransfer::class)
            ->where('reference_id', $transfer->id)
            ->where('type', $type)
            ->exists();
    }

    private function move(
        InventoryStock $stock,
        string $type,
        float $quantity,
        User $user,
        StockTransfer $transfer,
        ?float $unitCost = null,
        ?string $notes = null,
    ): void {
        try {
            $this->stock->recordMovement(
                stock: $stock,
                type: $type,
                quantity: $quantity,
                user: $user,
                unitCost: $unitCost,
                notes: $notes,
                reference: $transfer,
            );
        } catch (RuntimeException $e) {
            throw new InvalidArgumentException($e->getMessage());
        }
    }

    private function returnDispatchedStock(StockTransfer $transfer, User $user, ?string $reason): void
    {
        if ($this->hasMovement($transfer, 'transfer_in')) {
            throw new InvalidArgumentException('This shipment has already been received and cannot be rejected.');
        }

        foreach ($transfer->items as $item) {
            $sentQty = round((float) ($item->sent_quantity ?? 0), 4);

            if ($sentQty <= 0) {
                $item->update(['received_quantity' => 0]);

                continue;
            }

            $source = $this->ingredients->stockInOrOpen(
                (int) $item->ingredient_id,
                (int) $transfer->from_inventory_id,
                $item->unit_cost !== null ? (float) $item->unit_cost : null,
            );

            $this->move(
                stock: $source,
                type: 'transfer_in',
                quantity: $sentQty,
                user: $user,
                unitCost: $item->unit_cost !== null ? (float) $item->unit_cost : null,
                notes: $reason ?? "Destination rejected transfer #{$transfer->id}",
                transfer: $transfer,
            );

            $item->update(['received_quantity' => 0]);
        }
    }

    /**
     * @param  list<array{ingredient_id: int, quantity: float|int|string}>|null  $overrides
     * @return array<int, float>
     */
    private function resolveQuantities(StockTransfer $transfer, ?array $overrides, string $basis, string $exceededMessage): array
    {
        /** @var array<int, float> $caps */
        $caps = [];

        foreach ($transfer->items as $item) {
            $cap = $basis === 'sent_quantity' ? $item->sent_quantity : $item->quantity;
            $caps[(int) $item->ingredient_id] = round((float) $cap, 4);
        }

        $quantities = $caps;

        if ($overrides === null) {
            return $quantities;
        }

        foreach ($overrides as $line) {
            $ingredientId = (int) $line['ingredient_id'];

            if (! array_key_exists($ingredientId, $caps)) {
                throw new InvalidArgumentException('Ingredient is not on this transfer.');
            }

            $quantity = round((float) $line['quantity'], 4);

            if ($this->greaterThan($quantity, $caps[$ingredientId])) {
                throw new InvalidArgumentException($exceededMessage);
            }

            $quantities[$ingredientId] = $quantity;
        }

        return $quantities;
    }

    /**
     * @param  list<array{ingredient_id: int, quantity: float|int|string}>  $items
     */
    private function assertUniqueIngredients(array $items): void
    {
        $ids = array_map(fn (array $line): int => (int) $line['ingredient_id'], $items);

        if (count($ids) !== count(array_unique($ids))) {
            throw new InvalidArgumentException('Duplicate ingredient on this transfer.');
        }
    }

    private function greaterThan(float $left, float $right): bool
    {
        return round($left, 4) > round($right, 4);
    }

    /** @return list<string> */
    private function relations(): array
    {
        return [
            'fromInventory:id,name,name_ar,branch_id',
            'toInventory:id,name,name_ar,branch_id',
            'items.ingredient',
            'user:id,name',
            'preparedBy:id,name',
            'sentBy:id,name',
            'receivedBy:id,name',
            'cancelledBy:id,name',
        ];
    }
}
