<?php

declare(strict_types=1);

namespace App\Modules\POS\Menu\Services;

use App\Modules\POS\Menu\Models\MenuBranchCategoryOverride;
use App\Modules\POS\Menu\Models\MenuBranchItemOverride;
use App\Modules\POS\Menu\Models\MenuCategory;
use App\Modules\POS\Menu\Models\MenuItem;
use App\Modules\POS\Menu\Models\MenuItemSize;
use App\Modules\Tenant\Models\Branch;
use App\Shared\Support\Audit\AuditLogger;
use InvalidArgumentException;

class BranchMenuService
{
    /** @var array<int, BranchMenuState> */
    private array $cache = [];

    public function forBranch(int $branchId): BranchMenuState
    {
        if (isset($this->cache[$branchId])) {
            return $this->cache[$branchId];
        }

        $hiddenCategories = [];
        foreach (MenuBranchCategoryOverride::query()->where('branch_id', $branchId)->where('is_visible', false)->pluck('menu_category_id') as $id) {
            $hiddenCategories[(int) $id] = true;
        }

        $hiddenItems = [];
        $prices = [];
        $overrides = MenuBranchItemOverride::query()->where('branch_id', $branchId)->get();

        foreach ($overrides as $override) {
            if (! $override->is_available) {
                $hiddenItems[(int) $override->menu_item_id] = true;
            }

            if ($override->price !== null) {
                $prices[(int) $override->menu_item_id] = number_format((float) $override->price, 2, '.', '');
            }
        }

        return $this->cache[$branchId] = new BranchMenuState($hiddenCategories, $hiddenItems, $prices);
    }

    public function setCategoryVisibility(Branch $branch, MenuCategory $category, bool $isVisible): void
    {
        if ($isVisible && ! $category->is_visible) {
            throw new InvalidArgumentException('This category is hidden on the shared menu.');
        }

        $query = MenuBranchCategoryOverride::query()
            ->where('branch_id', $branch->id)
            ->where('menu_category_id', $category->id);

        if ($isVisible) {
            $query->delete();
        } else {
            MenuBranchCategoryOverride::query()->updateOrCreate(
                [
                    'branch_id' => $branch->id,
                    'menu_category_id' => $category->id,
                ],
                [
                    'tenant_id' => $branch->tenant_id,
                    'is_visible' => false,
                ],
            );
        }

        unset($this->cache[$branch->id]);
        AuditLogger::log('branch_menu.category_updated', $category, [
            'branch_id' => $branch->id,
            'is_visible' => $isVisible,
        ]);
    }

    public function setItem(Branch $branch, MenuItem $item, bool $isAvailable, ?float $price): void
    {
        $item->loadMissing('category');
        $normalizedPrice = $this->normalizePrice($price);

        if ($normalizedPrice !== null && abs((float) $normalizedPrice - (float) $item->price) < 0.001) {
            $normalizedPrice = null;
        }

        if ($isAvailable) {
            if (! $item->is_available) {
                throw new InvalidArgumentException('This item is unavailable on the shared menu.');
            }

            if ($item->category instanceof MenuCategory && ! $this->forBranch($branch->id)->categoryVisible($item->category)) {
                throw new InvalidArgumentException('This category is hidden on this branch.');
            }
        }

        if ($isAvailable && $normalizedPrice === null) {
            MenuBranchItemOverride::query()
                ->where('branch_id', $branch->id)
                ->where('menu_item_id', $item->id)
                ->delete();
        } else {
            MenuBranchItemOverride::query()->updateOrCreate(
                [
                    'branch_id' => $branch->id,
                    'menu_item_id' => $item->id,
                ],
                [
                    'tenant_id' => $branch->tenant_id,
                    'is_available' => $isAvailable,
                    'price' => $normalizedPrice,
                ],
            );
        }

        unset($this->cache[$branch->id]);
        AuditLogger::log('branch_menu.item_updated', $item, [
            'branch_id' => $branch->id,
            'is_available' => $isAvailable,
            'price' => $normalizedPrice,
        ]);
    }

    /** @return array<string, mixed> */
    public function show(Branch $branch): array
    {
        $state = $this->forBranch($branch->id);
        $categories = MenuCategory::query()->orderBy('sort_order')->get();
        $items = MenuItem::query()->with(['category', 'sizes'])->orderBy('sort_order')->get();

        return [
            'branch_id' => $branch->id,
            'categories' => $categories->map(fn (MenuCategory $category): array => [
                'id' => $category->id,
                'name_ar' => $category->name_ar,
                'name_en' => $category->name_en,
                'is_visible' => $category->is_visible,
                'branch_is_visible' => $state->categoryVisible($category),
            ])->values()->all(),
            'items' => $items->map(fn (MenuItem $item): array => [
                'id' => $item->id,
                'category_id' => $item->category_id,
                'name_ar' => $item->name_ar,
                'name_en' => $item->name_en,
                'price' => number_format((float) $item->price, 2, '.', ''),
                'is_available' => $item->is_available,
                'branch_is_available' => $state->itemAvailable($item),
                'branch_price' => $state->price($item),
                'sizes' => $item->sizes->map(fn (MenuItemSize $size): array => [
                    'id' => $size->id,
                    'name_ar' => $size->name_ar,
                    'price' => number_format((float) $size->price, 2, '.', ''),
                    'branch_price' => $state->sizePrice($item, $size),
                ])->values()->all(),
            ])->values()->all(),
        ];
    }

    private function normalizePrice(?float $price): ?string
    {
        if ($price === null) {
            return null;
        }

        return number_format(round($price, 2), 2, '.', '');
    }
}
