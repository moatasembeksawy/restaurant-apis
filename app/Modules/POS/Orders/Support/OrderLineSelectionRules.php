<?php

declare(strict_types=1);

namespace App\Modules\POS\Orders\Support;

final class OrderLineSelectionRules
{
    /**
     * Extra fields on a selection object so item parts can carry a chosen
     * dish, an ingredient, and a weight without breaking package payloads.
     *
     * @return array<string, mixed>
     */
    public static function fields(string $prefix = ''): array
    {
        return [
            $prefix.'part_id' => ['nullable', 'integer'],
            $prefix.'ingredient_id' => ['nullable', 'integer'],
            $prefix.'quantity' => ['nullable', 'numeric', 'min:0.0001'],
            $prefix.'weight' => ['nullable', 'numeric', 'min:0.0001'],
            $prefix.'grams' => ['nullable', 'numeric', 'min:0.0001'],
            $prefix.'menu_item_size_id' => ['nullable', 'integer'],
        ];
    }

    /**
     * The chosen size of the line's menu item, and of package slot picks.
     *
     * @return array<string, mixed>
     */
    public static function sizes(string $linePrefix = ''): array
    {
        return [
            $linePrefix.'menu_item_size_id' => ['nullable', 'integer'],
            $linePrefix.'package_selections.*.menu_item_size_id' => ['nullable', 'integer'],
            $linePrefix.'slots.*.menu_item_size_id' => ['nullable', 'integer'],
        ];
    }
}
