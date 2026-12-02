<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Stock\Models;

use App\Models\User;
use App\Modules\Tenant\Models\Branch;
use App\Shared\Domain\Models\BaseModel;
use Database\Factories\InventoryFactory;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A stock location. Owned by a branch, or standalone (warehouse, central kitchen) when branch_id is null.
 *
 * @property int $id
 * @property int|null $branch_id
 * @property string $name
 * @property bool $allow_negative_stock
 * @property bool $is_active
 */
class Inventory extends BaseModel
{
    use HasFactory;

    protected static function newFactory(): Factory
    {
        return InventoryFactory::new();
    }

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'name',
        'name_ar',
        'code',
        'allow_negative_stock',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'allow_negative_stock' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return HasMany<InventoryStock, $this> */
    public function stocks(): HasMany
    {
        return $this->hasMany(InventoryStock::class);
    }

    /** @return HasMany<Branch, $this> */
    public function salesBranches(): HasMany
    {
        return $this->hasMany(Branch::class, 'sales_inventory_id');
    }

    /** @return BelongsToMany<User, $this> */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'inventory_user')->withTimestamps();
    }
}
