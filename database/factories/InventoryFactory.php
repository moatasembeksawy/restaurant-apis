<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Modules\Inventory\Stock\Models\Inventory;
use App\Modules\Tenant\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Inventory>
 */
class InventoryFactory extends Factory
{
    protected $model = Inventory::class;

    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'branch_id' => null,
            'name' => fake()->city().' Warehouse',
            'allow_negative_stock' => true,
            'is_active' => true,
        ];
    }

    public function strict(): self
    {
        return $this->state(fn () => ['allow_negative_stock' => false]);
    }
}
