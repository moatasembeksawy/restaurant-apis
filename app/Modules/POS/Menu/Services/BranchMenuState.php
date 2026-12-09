<?php

declare(strict_types=1);

namespace App\Modules\POS\Menu\Services;

use App\Modules\POS\Menu\Models\MenuCategory;
use App\Modules\POS\Menu\Models\MenuItem;

/**
 * Resolved hide and price differences for one branch.
 */
final class BranchMenuState
{
    /**
     * @param  array<int, true>  $hiddenCategoryIds
     * @param  array<int, true>  $hiddenItemIds
     * @param  array<int, string>  $itemPrices
     */
    public function __construct(
        private readonly array $hiddenCategoryIds,
        private readonly array $hiddenItemIds,
        private readonly array $itemPrices,
    ) {}

    public function categoryVisible(MenuCategory $category): bool
    {
        return $category->is_visible && ! isset($this->hiddenCategoryIds[$category->id]);
    }

    public function itemAvailable(MenuItem $item): bool
    {
        if (! $item->is_available || isset($this->hiddenItemIds[$item->id])) {
            return false;
        }

        $category = $item->relationLoaded('category') ? $item->category : null;

        if ($category instanceof MenuCategory) {
            return $this->categoryVisible($category);
        }

        return ! isset($this->hiddenCategoryIds[$item->category_id]);
    }

    public function priceOverride(MenuItem $item): ?string
    {
        return $this->itemPrices[$item->id] ?? null;
    }

    public function price(MenuItem $item): string
    {
        return $this->priceOverride($item) ?? number_format((float) $item->price, 2, '.', '');
    }

    public function applyPrice(MenuItem $item): void
    {
        $override = $this->priceOverride($item);

        if ($override !== null) {
            $item->setAttribute('price', $override);
        }
    }
}
