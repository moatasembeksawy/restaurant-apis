<?php

declare(strict_types=1);

namespace App\Modules\POS\Packages\Services;

use App\Modules\POS\Menu\Models\MenuItem;
use App\Modules\POS\Menu\Models\MenuItemSize;
use App\Modules\POS\Menu\Services\BranchMenuService;
use App\Modules\POS\Orders\Models\Order;
use App\Modules\POS\Orders\Models\OrderItem;
use App\Modules\POS\Packages\Models\MenuPackage;
use App\Modules\POS\Packages\Models\MenuPackageSlot;
use App\Modules\POS\Packages\Models\MenuPackageSlotOption;
use App\Modules\Tenant\Models\Tenant;
use Illuminate\Support\Collection;
use InvalidArgumentException;

class PackageExpansionService
{
    public function __construct(private readonly BranchMenuService $branchMenus) {}

    /**
     * @param  array<string, mixed>  $line
     */
    public function addToOrder(Order $order, array $line): OrderItem
    {
        $tenant = app()->bound('tenant') ? app('tenant') : null;

        if (! $tenant instanceof Tenant || ! $tenant->hasFeature('menu_packages')) {
            throw new InvalidArgumentException('Menu packages are not enabled for this restaurant.');
        }

        $package = MenuPackage::query()
            ->with(MenuPackage::SLOT_RELATIONS)
            ->find($line['package_id']);

        if (! $package instanceof MenuPackage) {
            throw new InvalidArgumentException('Package not found.');
        }

        if (! $package->isSellable()) {
            throw new InvalidArgumentException(__('Package :package_id is unavailable.', ['package_id' => $package->id]));
        }

        $package->loadMissing('category');
        $hasSoldPrice = array_key_exists('unit_price', $line) && $line['unit_price'] !== null;

        if (
            ! $hasSoldPrice
            && $package->category !== null
            && ! $this->branchMenus->forBranch((int) $order->branch_id)->categoryVisible($package->category)
        ) {
            throw new InvalidArgumentException(__('Package :package_id is unavailable.', ['package_id' => $package->id]));
        }

        $quantity = max(1, (int) ($line['quantity'] ?? 1));
        $resolved = $this->resolveSelections($package, $this->incomingSelections($line));
        $catalogPrice = round((float) $package->price + $resolved['extra_price'], 2);
        $unitPrice = array_key_exists('unit_price', $line) && $line['unit_price'] !== null
            ? round((float) $line['unit_price'], 2)
            : $catalogPrice;

        if ($unitPrice < 0) {
            throw new InvalidArgumentException('Package price cannot be negative.');
        }

        $parent = $order->items()->create([
            'line_type' => OrderItem::LINE_PACKAGE,
            'menu_item_id' => null,
            'package_id' => $package->id,
            'parent_id' => null,
            'item_name_ar' => $package->name_ar,
            'unit_price' => $unitPrice,
            'quantity' => $quantity,
            'subtotal' => round($unitPrice * $quantity, 2),
            'status' => 'ready',
            'notes' => $line['notes'] ?? null,
            'selections' => $resolved['snapshot'],
            'client_item_id' => $line['client_item_id'] ?? null,
        ]);

        foreach ($resolved['components'] as $component) {
            $size = $component['size'] ?? null;

            $order->items()->create([
                'line_type' => OrderItem::LINE_COMPONENT,
                'menu_item_id' => $component['menu_item']->id,
                'menu_item_size_id' => $size?->id,
                'package_id' => $package->id,
                'parent_id' => $parent->id,
                'item_name_ar' => $component['menu_item']->nameWithSize($size),
                'size_name_ar' => $size?->name_ar,
                'unit_price' => 0,
                'quantity' => $component['quantity'] * $quantity,
                'subtotal' => 0,
                'status' => 'pending',
                'notes' => $component['notes'] ?? null,
            ]);
        }

        return $parent->fresh(['children']) ?? $parent;
    }

    /**
     * @param  array<int|string, mixed>  $selections
     * @return array{
     *     extra_price: float,
     *     snapshot: list<array{slot_id: int, menu_item_ids: list<int>, menu_item_size_ids: list<int|null>}>,
     *     components: list<array{menu_item: MenuItem, size: MenuItemSize|null, quantity: int, notes?: string|null}>
     * }
     */
    public function resolveSelections(MenuPackage $package, array $selections): array
    {
        $bySlot = $this->indexSelections($package, $selections);

        $extraPrice = 0.0;
        $components = [];
        $snapshot = [];

        foreach ($package->slots as $slot) {
            if ($slot->isFixed()) {
                $item = $slot->menuItem;
                if (! $item instanceof MenuItem || ! $item->is_available) {
                    throw new InvalidArgumentException(__('Package slot :slot_id is unavailable.', ['slot_id' => $slot->id]));
                }

                $components[] = [
                    'menu_item' => $item,
                    'size' => $this->componentSize($item, $slot->menu_item_size_id, $slot->id),
                    'quantity' => max(1, (int) $slot->quantity),
                ];

                continue;
            }

            $selected = $bySlot[$slot->id] ?? [];
            $count = count($selected);
            $min = (int) $slot->min_select;
            $max = (int) $slot->max_select;

            if ($count < $min || $count > $max) {
                throw new InvalidArgumentException(
                    __('Slot :slot_id requires between :min and :max selections.', [
                        'slot_id' => $slot->id,
                        'min' => $slot->min_select,
                        'max' => $slot->max_select,
                    ]),
                );
            }

            $itemIds = [];
            $sizeIds = [];

            foreach ($selected as $option) {
                if (! $option instanceof MenuPackageSlotOption || ! $option->isSellable() || ! $option->menuItem instanceof MenuItem) {
                    throw new InvalidArgumentException(__('Menu item :menu_item_id is not a valid option for slot :slot_id.', [
                        'menu_item_id' => $option instanceof MenuPackageSlotOption ? $option->menu_item_id : $option,
                        'slot_id' => $slot->id,
                    ]));
                }

                $size = $this->componentSize($option->menuItem, $option->menu_item_size_id, $slot->id);
                $extraPrice += (float) $option->extra_price;
                $components[] = [
                    'menu_item' => $option->menuItem,
                    'size' => $size,
                    'quantity' => max(1, (int) $slot->quantity),
                ];
                $itemIds[] = (int) $option->menu_item_id;
                $sizeIds[] = $size?->id;
            }

            $snapshot[] = [
                'slot_id' => $slot->id,
                'menu_item_ids' => $itemIds,
                'menu_item_size_ids' => $sizeIds,
            ];
        }

        return [
            'extra_price' => round($extraPrice, 2),
            'snapshot' => $snapshot,
            'components' => $components,
        ];
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array<int|string, mixed>
     */
    private function incomingSelections(array $line): array
    {
        $selections = $line['selections'] ?? $line['slots'] ?? [];
        if (! is_array($selections)) {
            $selections = [];
        }

        if (isset($line['package_selections']) && is_array($line['package_selections'])) {
            foreach ($line['package_selections'] as $selection) {
                $selections[] = $selection;
            }
        }

        foreach ($this->numericIds($line['menu_item_ids'] ?? null) as $id) {
            $selections[] = $id;
        }

        if (isset($line['menu_item_id']) && is_numeric($line['menu_item_id'])) {
            $sizeId = MenuItemSize::idFrom($line);
            $selections[] = $sizeId === null
                ? (int) $line['menu_item_id']
                : ['menu_item_id' => (int) $line['menu_item_id'], 'menu_item_size_id' => $sizeId];
        }

        return $selections;
    }

    /**
     * Each slot maps to the chosen options. A bare int is a menu item the
     * slot does not offer; it is reported after the selection count check.
     *
     * @param  array<int|string, mixed>  $selections
     * @return array<int, list<MenuPackageSlotOption|int>>
     */
    private function indexSelections(MenuPackage $package, array $selections): array
    {
        /** @var Collection<int, MenuPackageSlot> $choiceSlots */
        $choiceSlots = $package->slots
            ->filter(fn (MenuPackageSlot $slot): bool => ! $slot->isFixed())
            ->values();

        $bySlot = [];
        $unassigned = [];
        $isList = array_is_list($selections);

        foreach ($selections as $key => $selection) {
            $slotId = $this->slotIdFrom($selection);
            if ($slotId < 1 && ! $isList && is_numeric($key) && (int) $key > 0) {
                $slotId = (int) $key;
            }

            $itemIds = $this->menuItemIdsFrom($selection);
            $sizeId = MenuItemSize::idFrom($selection);
            $matchedSlot = $slotId > 0 ? $choiceSlots->firstWhere('id', $slotId) : null;

            if (! $matchedSlot instanceof MenuPackageSlot && $slotId > 0) {
                $matchedSlot = $this->slotForOptionId($choiceSlots, $slotId);
                if ($matchedSlot instanceof MenuPackageSlot && $itemIds === []) {
                    $option = $matchedSlot->options->firstWhere('id', $slotId);
                    if ($option instanceof MenuPackageSlotOption) {
                        $bySlot[$matchedSlot->id][] = $option;

                        continue;
                    }
                }
            }

            if ($matchedSlot instanceof MenuPackageSlot) {
                foreach ($itemIds as $itemId) {
                    $bySlot[$matchedSlot->id][] = $this->optionFor($matchedSlot, $itemId, $sizeId) ?? $itemId;
                }

                continue;
            }

            if ($slotId > 0 && $itemIds === []) {
                $unassigned[] = ['id' => $slotId, 'size_id' => null];
            }

            foreach ($itemIds as $itemId) {
                $unassigned[] = ['id' => $itemId, 'size_id' => $sizeId];
            }
        }

        foreach ($unassigned as $candidate) {
            $this->assignItemToSlot($bySlot, $choiceSlots, $candidate['id'], $candidate['size_id']);
        }

        foreach ($choiceSlots as $slot) {
            $bySlot[$slot->id] = $this->uniqueSelections($bySlot[$slot->id] ?? []);

            if ($bySlot[$slot->id] !== []) {
                continue;
            }

            $available = $slot->options
                ->filter(fn (MenuPackageSlotOption $option): bool => $option->isSellable())
                ->values();

            $min = (int) $slot->min_select;
            if ($available->count() === $min && $min <= (int) $slot->max_select) {
                $bySlot[$slot->id] = $available->all();
            }
        }

        return $bySlot;
    }

    /**
     * @param  list<MenuPackageSlotOption|int>  $selected
     * @return list<MenuPackageSlotOption|int>
     */
    private function uniqueSelections(array $selected): array
    {
        $unique = [];

        foreach ($selected as $entry) {
            $key = $entry instanceof MenuPackageSlotOption ? 'option:'.$entry->id : 'item:'.$entry;
            $unique[$key] ??= $entry;
        }

        return array_values($unique);
    }

    /**
     * Without a size, prefer the option that is not tied to a size, then any
     * sellable one, so older clients that only send menu_item_id still work.
     */
    private function optionFor(MenuPackageSlot $slot, int $menuItemId, ?int $sizeId): ?MenuPackageSlotOption
    {
        $candidates = $slot->options->filter(
            fn (MenuPackageSlotOption $option): bool => (int) $option->menu_item_id === $menuItemId,
        );

        if ($sizeId !== null) {
            return $candidates->first(
                fn (MenuPackageSlotOption $option): bool => (int) $option->menu_item_size_id === $sizeId,
            );
        }

        return $candidates->first(fn (MenuPackageSlotOption $option): bool => $option->menu_item_size_id === null)
            ?? $candidates->first(fn (MenuPackageSlotOption $option): bool => $option->isSellable())
            ?? $candidates->first();
    }

    /**
     * @param  array<int, list<MenuPackageSlotOption|int>>  $bySlot
     * @param  Collection<int, MenuPackageSlot>  $choiceSlots
     */
    private function assignItemToSlot(array &$bySlot, Collection $choiceSlots, int $candidateId, ?int $sizeId): bool
    {
        foreach ($choiceSlots as $slot) {
            $option = $this->optionFor($slot, $candidateId, $sizeId);

            if (! $option instanceof MenuPackageSlotOption && $sizeId === null) {
                $option = $slot->options->firstWhere('id', $candidateId);
            }

            if (! $option instanceof MenuPackageSlotOption) {
                continue;
            }

            $current = $bySlot[$slot->id] ?? [];
            foreach ($current as $entry) {
                if ($entry instanceof MenuPackageSlotOption && $entry->id === $option->id) {
                    return true;
                }
            }

            if (count($current) >= (int) $slot->max_select) {
                continue;
            }

            $bySlot[$slot->id] = [...$current, $option];

            return true;
        }

        return false;
    }

    private function componentSize(MenuItem $item, ?int $sizeId, int $slotId): ?MenuItemSize
    {
        try {
            return $item->resolveSize($sizeId);
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException(__('Package slot :slot_id is unavailable.', ['slot_id' => $slotId]));
        }
    }

    /**
     * @param  Collection<int, MenuPackageSlot>  $choiceSlots
     */
    private function slotForOptionId(Collection $choiceSlots, int $optionId): ?MenuPackageSlot
    {
        return $choiceSlots->first(
            fn (MenuPackageSlot $slot): bool => $slot->options->contains(
                fn (MenuPackageSlotOption $option): bool => (int) $option->id === $optionId,
            ),
        );
    }

    private function slotIdFrom(mixed $selection): int
    {
        if (! is_array($selection)) {
            return 0;
        }

        foreach (['slot_id', 'id'] as $key) {
            if (isset($selection[$key]) && is_numeric($selection[$key]) && (int) $selection[$key] > 0) {
                return (int) $selection[$key];
            }
        }

        return 0;
    }

    /**
     * @return list<int>
     */
    private function menuItemIdsFrom(mixed $selection): array
    {
        if (is_numeric($selection)) {
            return [(int) $selection];
        }

        if (! is_array($selection)) {
            return [];
        }

        if ($selection !== [] && array_is_list($selection) && is_numeric($selection[0] ?? null)) {
            return $this->numericIds($selection);
        }

        $ids = [];

        foreach (['menu_item_ids', 'selected_menu_item_ids', 'selected_ids'] as $key) {
            if (array_key_exists($key, $selection)) {
                $ids = [...$ids, ...$this->numericIds($selection[$key])];
            }
        }

        foreach (['menu_item_id', 'selected_menu_item_id', 'option_id'] as $key) {
            if (isset($selection[$key]) && is_numeric($selection[$key])) {
                $ids[] = (int) $selection[$key];
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @return list<int>
     */
    private function numericIds(mixed $value): array
    {
        if (is_numeric($value)) {
            return [(int) $value];
        }

        if (! is_array($value)) {
            return [];
        }

        $ids = [];
        foreach ($value as $id) {
            if (is_numeric($id) && (int) $id > 0) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }
}
