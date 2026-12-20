<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\POS\Menu\Models\MenuCategory;
use App\Modules\POS\Menu\Models\MenuItem;
use App\Modules\Tenant\Models\Branch;
use App\Modules\Tenant\Models\Tenant;

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create(['plan' => 'pro', 'status' => 'active']);
    $this->branch = Branch::factory()->create(['tenant_id' => $this->tenant->id, 'is_default' => true]);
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

    app()->instance('tenant', $this->tenant);
    $this->token = $this->manager->createToken('test')->plainTextToken;

    $this->category = MenuCategory::factory()->create([
        'tenant_id' => $this->tenant->id,
        'name_ar' => 'خيارات',
        'is_visible' => true,
    ]);
    $this->item = MenuItem::factory()->create([
        'tenant_id' => $this->tenant->id,
        'category_id' => $this->category->id,
        'name_ar' => 'أرز أبيض',
        'is_available' => true,
    ]);
});

it('keeps a hidden category available to managers while selling menus omit it', function (): void {
    $this->withToken($this->token)
        ->patchJson("/api/v1/menu/categories/{$this->category->id}", [
            'is_visible' => false,
        ])
        ->assertOk()
        ->assertJsonPath('data.is_visible', false);

    $selling = collect($this->withToken($this->token)->getJson('/api/v1/menu/categories')->assertOk()->json('data'))
        ->pluck('id');
    expect($selling)->not->toContain($this->category->id);

    $this->withToken($this->token)
        ->getJson("/api/v1/menu/categories/{$this->category->id}")
        ->assertOk()
        ->assertJsonPath('data.id', $this->category->id)
        ->assertJsonPath('data.is_visible', false)
        ->assertJsonPath('data.items.0.id', $this->item->id);

    $managed = collect(
        $this->withToken($this->token)
            ->getJson('/api/v1/menu/categories?include_hidden=1')
            ->assertOk()
            ->json('data'),
    )->pluck('id');
    expect($managed)->toContain($this->category->id);

    $managedForBranch = collect(
        $this->withToken($this->token)
            ->getJson('/api/v1/menu/categories?branch_id='.$this->branch->id.'&include_hidden=1')
            ->assertOk()
            ->json('data'),
    );
    $hidden = $managedForBranch->firstWhere('id', $this->category->id);
    expect($hidden)->not->toBeNull();
    expect(collect($hidden['available_items'])->pluck('id'))->toContain($this->item->id);

    $sellingItems = collect(
        $this->withToken($this->token)
            ->getJson('/api/v1/menu/items?branch_id='.$this->branch->id)
            ->assertOk()
            ->json('data'),
    )->pluck('id');
    expect($sellingItems)->not->toContain($this->item->id);

    $managedItems = collect(
        $this->withToken($this->token)
            ->getJson('/api/v1/menu/items?branch_id='.$this->branch->id.'&include_hidden=1')
            ->assertOk()
            ->json('data'),
    )->pluck('id');
    expect($managedItems)->toContain($this->item->id);

    $qrCategories = collect(
        $this->getJson("/api/v1/qr/{$this->branch->qr_menu_token}/menu")->assertOk()->json('data.categories'),
    )->pluck('id');
    expect($qrCategories)->not->toContain($this->category->id);
});

it('stops a waiter from listing hidden categories', function (): void {
    $this->category->update(['is_visible' => false]);

    $this->withToken($this->waiter->createToken('test')->plainTextToken)
        ->getJson('/api/v1/menu/categories?include_hidden=1')
        ->assertForbidden();

    $this->withToken($this->waiter->createToken('test')->plainTextToken)
        ->getJson('/api/v1/menu/items?include_hidden=1')
        ->assertForbidden();
});
