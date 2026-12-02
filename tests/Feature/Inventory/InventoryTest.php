<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Inventory\Recipes\Models\Recipe;
use App\Modules\Inventory\Stock\Models\Inventory;
use App\Modules\Inventory\Stock\Models\InventoryStock;
use App\Modules\POS\Menu\Models\MenuCategory;
use App\Modules\POS\Menu\Models\MenuItem;
use App\Modules\POS\Orders\Models\Order;
use App\Modules\POS\Orders\Models\OrderItem;
use App\Modules\Tenant\BusinessDays\Models\BusinessDay;
use App\Modules\Tenant\Models\Branch;
use App\Modules\Tenant\Models\Tenant;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake();

    $this->tenant = Tenant::factory()->create(['plan' => 'pro', 'status' => 'active']);
    $this->branch = Branch::factory()->create(['tenant_id' => $this->tenant->id]);

    $this->owner = User::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'role' => 'owner',
        'is_active' => true,
    ]);

    app()->instance('tenant', $this->tenant);
    $this->token = $this->owner->createToken('test')->plainTextToken;
});

it('gives every new branch its own linked inventory', function (): void {
    $inventory = Inventory::query()->find($this->branch->sales_inventory_id);

    expect($inventory)->not->toBeNull();
    expect($inventory->branch_id)->toBe($this->branch->id);
    expect($inventory->allow_negative_stock)->toBeTrue();
});

it('creates a standalone inventory and lists it', function (): void {
    $this->withToken($this->token)
        ->postJson('/api/v1/inventory/inventories', [
            'name' => 'Central kitchen',
            'name_ar' => 'المطبخ المركزي',
            'code' => 'CK',
            'allow_negative_stock' => false,
        ])
        ->assertCreated()
        ->assertJsonPath('data.branch_id', null)
        ->assertJsonPath('data.code', 'CK')
        ->assertJsonPath('data.allow_negative_stock', false);

    $this->withToken($this->token)
        ->getJson('/api/v1/inventory/inventories?standalone=1')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Central kitchen');

    $this->withToken($this->token)
        ->postJson('/api/v1/inventory/inventories', ['name' => 'Duplicate', 'code' => 'CK'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.code', 'INVENTORY_ERROR');
});

it('enforces the plan inventory limit', function (): void {
    Inventory::factory()->count(2)->create(['tenant_id' => $this->tenant->id]);

    $this->withToken($this->token)
        ->postJson('/api/v1/inventory/inventories', ['name' => 'Fourth'])
        ->assertPaymentRequired()
        ->assertJsonPath('errors.0.code', 'PLAN_LIMIT_EXCEEDED');
});

it('only lets owners and managers manage inventories', function (): void {
    $storekeeper = User::factory()->create([
        'tenant_id' => $this->tenant->id,
        'role' => 'storekeeper',
        'is_active' => true,
    ]);
    $storekeeper->givePermissionTo(['inventory.view', 'inventory.manage']);

    $this->withToken($storekeeper->createToken('test')->plainTextToken)
        ->postJson('/api/v1/inventory/inventories', ['name' => 'Rogue store'])
        ->assertForbidden();
});

it('links, unlinks and relinks a branch sales inventory', function (): void {
    $central = Inventory::factory()->create(['tenant_id' => $this->tenant->id]);

    $this->withToken($this->token)
        ->patchJson("/api/v1/branches/{$this->branch->id}", ['sales_inventory_id' => null])
        ->assertOk()
        ->assertJsonPath('data.sales_inventory_id', null);

    $this->withToken($this->token)
        ->patchJson("/api/v1/branches/{$this->branch->id}", ['sales_inventory_id' => $central->id])
        ->assertOk()
        ->assertJsonPath('data.sales_inventory_id', $central->id);

    $central->update(['is_active' => false]);
    $other = Inventory::factory()->create(['tenant_id' => $this->tenant->id, 'is_active' => false]);

    $this->withToken($this->token)
        ->patchJson("/api/v1/branches/{$this->branch->id}", ['sales_inventory_id' => $other->id])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.message', 'This inventory is inactive.');
});

it('blocks deactivating an inventory that is in use', function (): void {
    $inventoryId = $this->branch->sales_inventory_id;

    $this->withToken($this->token)
        ->postJson("/api/v1/inventory/inventories/{$inventoryId}/deactivate")
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.message', 'A branch still sells from this inventory. Unlink it first.');

    $this->branch->update(['sales_inventory_id' => null]);
    InventoryStock::factory()->create([
        'tenant_id' => $this->tenant->id,
        'inventory_id' => $inventoryId,
        'current_stock' => 3,
    ]);

    $this->withToken($this->token)
        ->postJson("/api/v1/inventory/inventories/{$inventoryId}/deactivate")
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.message', 'This inventory still holds stock. Transfer or adjust it to zero first.');

    InventoryStock::query()->where('inventory_id', $inventoryId)->update(['current_stock' => 0]);

    $this->withToken($this->token)
        ->postJson("/api/v1/inventory/inventories/{$inventoryId}/deactivate")
        ->assertOk()
        ->assertJsonPath('data.is_active', false);
});

it('limits a storekeeper to assigned inventories', function (): void {
    $central = Inventory::factory()->create(['tenant_id' => $this->tenant->id]);
    $storekeeper = User::factory()->create([
        'tenant_id' => $this->tenant->id,
        'role' => 'storekeeper',
        'is_active' => true,
    ]);
    $storekeeper->givePermissionTo(['inventory.view']);

    $this->withToken($this->token)
        ->putJson("/api/v1/inventory/inventories/{$central->id}/users", ['user_ids' => [$storekeeper->id]])
        ->assertOk()
        ->assertJsonPath('data.users.0.id', $storekeeper->id);

    $this->app['auth']->forgetGuards();
    $storekeeperToken = $storekeeper->createToken('test')->plainTextToken;

    $this->withToken($storekeeperToken)
        ->getJson('/api/v1/inventory/inventories')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $central->id);

    $this->withToken($storekeeperToken)
        ->getJson("/api/v1/inventory/inventories/{$this->branch->sales_inventory_id}")
        ->assertForbidden()
        ->assertJsonPath('errors.0.code', 'INVENTORY_ACCESS_DENIED');
});

it('opens stock by branch id for older clients', function (): void {
    $ingredient = InventoryStock::factory()->create(['tenant_id' => $this->tenant->id])->ingredient;

    $this->withToken($this->token)
        ->postJson('/api/v1/inventory/stock', [
            'ingredient_id' => $ingredient->id,
            'branch_id' => $this->branch->id,
            'current_stock' => 4,
        ])
        ->assertCreated()
        ->assertJsonPath('data.inventory_id', $this->branch->sales_inventory_id);
});

it('breaks down shared inventory consumption by branch in the business day report', function (): void {
    $second = Branch::factory()->create(['tenant_id' => $this->tenant->id, 'is_default' => false]);
    $second->update(['sales_inventory_id' => $this->branch->sales_inventory_id]);

    $stock = InventoryStock::factory()->create([
        'tenant_id' => $this->tenant->id,
        'inventory_id' => $this->branch->sales_inventory_id,
        'current_stock' => 10,
        'unit_cost' => 2,
    ]);

    $category = MenuCategory::factory()->create(['tenant_id' => $this->tenant->id]);
    $menuItem = MenuItem::factory()->create(['tenant_id' => $this->tenant->id, 'category_id' => $category->id, 'price' => 50]);
    Recipe::create(['tenant_id' => $this->tenant->id, 'menu_item_id' => $menuItem->id, 'ingredient_id' => $stock->ingredient_id, 'quantity' => 1]);

    $sell = function (Branch $branch, int $quantity) use ($menuItem): void {
        $cashier = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $branch->id,
            'role' => 'cashier',
            'is_active' => true,
        ]);
        startCashierShift($cashier);

        $order = Order::factory()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $branch->id,
            'status' => 'ready',
            'total' => 50 * $quantity,
        ]);
        OrderItem::create([
            'order_id' => $order->id,
            'menu_item_id' => $menuItem->id,
            'item_name_ar' => $menuItem->name_ar,
            'unit_price' => 50,
            'quantity' => $quantity,
            'subtotal' => 50 * $quantity,
            'status' => 'ready',
        ]);

        $this->app['auth']->forgetGuards();
        $this->withToken($cashier->createToken('test')->plainTextToken)
            ->postJson("/api/v1/orders/{$order->id}/pay", ['method' => 'cash', 'amount' => 50 * $quantity])
            ->assertOk();
    };

    $sell($this->branch, 2);
    $sell($second, 3);

    expect((float) $stock->fresh()->current_stock)->toBe(5.0);

    $dayId = (int) BusinessDay::query()
        ->where('branch_id', $this->branch->id)
        ->value('id');

    $this->app['auth']->forgetGuards();
    $report = $this->withToken($this->token)
        ->getJson("/api/v1/business-days/{$dayId}/report")
        ->assertOk();

    expect($report->json('data.inventory.inventory_id'))->toBe($this->branch->sales_inventory_id);
    expect($report->json('data.inventory.shared_with_branches'))->toBe([$second->id]);

    $byBranch = collect($report->json('data.inventory.consumption_by_branch'))->keyBy('branch_id');
    expect((float) $byBranch[$this->branch->id]['ingredients'][0]['consumed'])->toBe(2.0);
    expect((float) $byBranch[$second->id]['ingredients'][0]['consumed'])->toBe(3.0);

    $ledger = collect($report->json('data.inventory.ledger'))->firstWhere('ingredient_id', $stock->ingredient_id);
    expect((float) $ledger['consumed'])->toBe(5.0);
    expect((float) $ledger['remaining'])->toBe(5.0);
});
