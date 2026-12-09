<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\POS\Menu\Models\MenuCategory;
use App\Modules\POS\Menu\Models\MenuItem;
use App\Modules\POS\Orders\Models\OrderItem;
use App\Modules\POS\Tables\Models\FloorTable;
use App\Modules\Tenant\Models\Branch;
use App\Modules\Tenant\Models\Tenant;

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create([
        'plan' => 'growth',
        'status' => 'active',
    ]);
    $this->branch = Branch::factory()->create([
        'tenant_id' => $this->tenant->id,
        'is_default' => true,
    ]);
    $this->otherBranch = Branch::factory()->create([
        'tenant_id' => $this->tenant->id,
    ]);
    $this->manager = User::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'role' => 'manager',
        'is_active' => true,
    ]);
    $this->waiter = User::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'role' => 'waiter',
        'is_active' => true,
    ]);
    $this->category = MenuCategory::factory()->create([
        'tenant_id' => $this->tenant->id,
        'name_ar' => 'مشروبات',
        'is_visible' => true,
    ]);
    $this->item = MenuItem::factory()->create([
        'tenant_id' => $this->tenant->id,
        'category_id' => $this->category->id,
        'name_ar' => 'شاي',
        'price' => 20,
        'is_available' => true,
    ]);
    $this->table = FloorTable::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'status' => 'free',
    ]);

    app()->instance('tenant', $this->tenant);
    $this->token = $this->manager->createToken('test')->plainTextToken;
});

it('hides a category on one branch and keeps it on the other', function (): void {
    $this->withToken($this->token)
        ->putJson("/api/v1/menu/branches/{$this->otherBranch->id}/categories/{$this->category->id}", [
            'is_visible' => false,
        ])
        ->assertOk()
        ->assertJsonPath('data.categories.0.branch_is_visible', false);

    $this->branch->refresh();
    $this->otherBranch->refresh();

    $first = collect($this->getJson("/api/v1/qr/{$this->branch->qr_menu_token}/menu")->assertOk()->json('data.categories'))
        ->pluck('name_ar');
    $second = collect($this->getJson("/api/v1/qr/{$this->otherBranch->qr_menu_token}/menu")->assertOk()->json('data.categories'))
        ->pluck('name_ar');

    expect($first)->toContain('مشروبات');
    expect($second)->not->toContain('مشروبات');

    $shared = collect($this->withToken($this->token)->getJson('/api/v1/menu/categories')->assertOk()->json('data'))
        ->pluck('name_ar');
    expect($shared)->toContain('مشروبات');
});

it('hides an item and uses a branch price without changing the shared menu', function (): void {
    $this->withToken($this->token)
        ->putJson("/api/v1/menu/branches/{$this->branch->id}/items/{$this->item->id}", [
            'is_available' => true,
            'price' => 35,
        ])
        ->assertOk()
        ->assertJsonPath('data.items.0.price', '20.00')
        ->assertJsonPath('data.items.0.branch_price', '35.00');

    $this->branch->refresh();

    $qrItem = $this->getJson("/api/v1/qr/{$this->branch->qr_menu_token}/menu")
        ->assertOk()
        ->json('data.categories.0.items.0');

    expect($qrItem['price'])->toBe('35.00');

    $this->withToken($this->waiter->createToken('test')->plainTextToken)
        ->postJson('/api/v1/orders', [
            'branch_id' => $this->branch->id,
            'floor_table_id' => $this->table->id,
            'channel' => 'dine_in',
            'items' => [
                ['menu_item_id' => $this->item->id, 'quantity' => 1],
            ],
        ])
        ->assertCreated();

    expect(OrderItem::query()->value('unit_price'))->toBe('35.00');
    expect($this->item->fresh()->price)->toBe('20.00');

    $this->withToken($this->token)
        ->putJson("/api/v1/menu/branches/{$this->otherBranch->id}/items/{$this->item->id}", [
            'is_available' => false,
            'price' => null,
        ])
        ->assertOk()
        ->assertJsonPath('data.items.0.branch_is_available', false);

    $this->otherBranch->refresh();
    $otherCategories = $this->getJson("/api/v1/qr/{$this->otherBranch->qr_menu_token}/menu")
        ->assertOk()
        ->json('data.categories');

    expect($otherCategories)->toBe([]);

    $selling = $this->withToken($this->token)
        ->getJson('/api/v1/menu/categories?branch_id='.$this->branch->id)
        ->assertOk()
        ->json('data.0.available_items.0.price');

    expect($selling)->toBe('35.00');
});

it('rejects an order for an item hidden on that branch', function (): void {
    $this->withToken($this->token)
        ->putJson("/api/v1/menu/branches/{$this->branch->id}/items/{$this->item->id}", [
            'is_available' => false,
        ])
        ->assertOk();

    $this->withToken($this->waiter->createToken('test')->plainTextToken)
        ->postJson('/api/v1/orders', [
            'branch_id' => $this->branch->id,
            'floor_table_id' => $this->table->id,
            'channel' => 'dine_in',
            'items' => [
                ['menu_item_id' => $this->item->id, 'quantity' => 1],
            ],
        ])
        ->assertStatus(422);
});

it('stops a waiter from changing another branch menu', function (): void {
    $this->withToken($this->waiter->createToken('test')->plainTextToken)
        ->putJson("/api/v1/menu/branches/{$this->otherBranch->id}/categories/{$this->category->id}", [
            'is_visible' => false,
        ])
        ->assertForbidden();
});

it('sends the branch price and availability in the offline snapshot', function (): void {
    $this->withToken($this->token)
        ->putJson("/api/v1/menu/branches/{$this->branch->id}/items/{$this->item->id}", [
            'is_available' => true,
            'price' => 18,
        ])
        ->assertOk();

    $snapshot = $this->withToken($this->waiter->createToken('test')->plainTextToken)
        ->getJson('/api/v1/offline/bootstrap?branch_id='.$this->branch->id)
        ->assertOk()
        ->json('data.menu_items.0');

    expect($snapshot['price'])->toEqual(18);
    expect($snapshot['is_available'])->toBeTrue();
});
