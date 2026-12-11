<?php

declare(strict_types=1);

namespace App\Modules\POS\Menu\Http\Requests;

final class MenuItemSizeRules
{
    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'sizes' => ['sometimes', 'array', 'max:20'],
            'sizes.*.id' => ['nullable', 'integer'],
            'sizes.*.name_ar' => ['required', 'string', 'max:100', 'distinct'],
            'sizes.*.name_en' => ['nullable', 'string', 'max:100'],
            'sizes.*.price' => ['required', 'numeric', 'min:0'],
            'sizes.*.cost_price' => ['nullable', 'numeric', 'min:0'],
            'sizes.*.is_default' => ['sometimes', 'boolean'],
            'sizes.*.is_available' => ['sometimes', 'boolean'],
            'sizes.*.sort_order' => ['nullable', 'integer', 'min:0'],
        ];
    }
}
