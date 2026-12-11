<?php

declare(strict_types=1);

namespace App\Modules\POS\Menu\Models;

use App\Modules\Inventory\Recipes\Models\Recipe;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MenuItemSize extends Model
{
    protected $fillable = [
        'menu_item_id',
        'name_ar',
        'name_en',
        'price',
        'cost_price',
        'is_default',
        'is_available',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'cost_price' => 'decimal:2',
            'is_default' => 'boolean',
            'is_available' => 'boolean',
        ];
    }

    /** @return BelongsTo<MenuItem, $this> */
    public function menuItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class);
    }

    /** @return HasMany<Recipe, $this> */
    public function recipes(): HasMany
    {
        return $this->hasMany(Recipe::class);
    }

    public static function idFrom(mixed $payload): ?int
    {
        if (! is_array($payload)) {
            return null;
        }

        foreach (['menu_item_size_id', 'size_id'] as $key) {
            if (isset($payload[$key]) && is_numeric($payload[$key]) && (int) $payload[$key] > 0) {
                return (int) $payload[$key];
            }
        }

        return null;
    }
}
