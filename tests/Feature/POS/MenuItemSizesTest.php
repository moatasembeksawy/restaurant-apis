<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Inventory\Stock\Models\InventoryStock;
use App\Modules\Inventory\Stock\Services\StockService;
use App\Modules\POS\Menu\Models\MenuBranchItemOverride;
use App\Modules\POS\Menu\Models\MenuCategory;
use App\Modules\POS\Menu\Models\MenuItem;
use App\Modules\POS\Menu\Models\MenuItemSize;
use App\Modules\POS\Orders\Models\Order;
use App\Modules\POS\Orders\Models\OrderItem;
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
    $this->category = MenuCategory::factory()->create(['tenant_id' => $this->tenant->id]);

    app()->instance('tenant', $this->tenant);
    $this->token = $this->manager->createToken('test')->plainTextToken;
});

function createSizedPizza(object $ctx): MenuItem
{
    $response = test()->withToken($ctx->token)
        ->postJson('/api/v1/menu/items', [
            'category_id' => $ctx->category->id,
            'name_ar' => 'بيتزا',
            'sizes' => [
                ['name_ar' => 'صغير', 'price' => 60],
                ['name_ar' => 'وسط', 'price' => 80, 'is_default' => true],
                ['name_ar' => 'كبير', 'price' => 100],
            ],
        ])
        ->assertCreated();

    return MenuItem::query()->with('sizes')->findOrFail($response->json('data.id'));
}

function sizeNamed(MenuItem $item, string $name): MenuItemSize
{
    return $item->sizes->firstWhere('name_ar', $name);
}

/**
 * @param  array<string, mixed>  $line
 */
function placeSizedOrder(object $ctx, array $line): Order
{
    $response = test()->withToken($ctx->token)
        ->postJson('/api/v1/orders', [
            'branch_id' => $ctx->branch->id,
            'channel' => 'dine_in',
            'items' => [['quantity' => 1, ...$line]],
        ])
        ->assertCreated();

    return Order::query()->with('items')->findOrFail($response->json('data.id'));
}

it('creates an item with sizes and uses the default size as its price', function (): void {
    $pizza = createSizedPizza($this);

    expect($pizza->sizes)->toHaveCount(3);
    expect((float) $pizza->price)->toBe(80.0);
    expect(sizeNamed($pizza, 'وسط')->is_default)->toBeTrue();
    expect(sizeNamed($pizza, 'صغير')->is_default)->toBeFalse();

    $this->withToken($this->token)
        ->getJson("/api/v1/menu/items/{$pizza->id}")
        ->assertOk()
        ->assertJsonCount(3, 'data.sizes')
        ->assertJsonPath('data.sizes.0.name_ar', 'صغير');
});

it('still requires a price for items without sizes', function (): void {
    $this->withToken($this->token)
        ->postJson('/api/v1/menu/items', [
            'category_id' => $this->category->id,
            'name_ar' => 'شاي',
        ])
        ->assertUnprocessable();
});

it('updates sizes in place so their ids stay stable', function (): void {
    $pizza = createSizedPizza($this);
    $large = sizeNamed($pizza, 'كبير');
    $medium = sizeNamed($pizza, 'وسط');

    $this->withToken($this->token)
        ->putJson("/api/v1/menu/items/{$pizza->id}", [
            'sizes' => [
                ['id' => $medium->id, 'name_ar' => 'وسط', 'price' => 85, 'is_default' => true],
                ['id' => $large->id, 'name_ar' => 'كبير', 'price' => 110],
                ['name_ar' => 'عائلي', 'price' => 140],
            ],
        ])
        ->assertOk()
        ->assertJsonCount(3, 'data.sizes');

    expect((float) $large->fresh()->price)->toBe(110.0);
    expect((float) $pizza->fresh()->price)->toBe(85.0);
    expect(MenuItemSize::query()->where('menu_item_id', $pizza->id)->where('name_ar', 'صغير')->exists())->toBeFalse();
});

it('prices an order line from the chosen size and names it with the size', function (): void {
    $pizza = createSizedPizza($this);
    $large = sizeNamed($pizza, 'كبير');

    $order = placeSizedOrder($this, ['menu_item_id' => $pizza->id, 'menu_item_size_id' => $large->id, 'quantity' => 2]);
    $line = $order->items->first();

    expect((float) $line->unit_price)->toBe(100.0);
    expect((float) $line->subtotal)->toBe(200.0);
    expect($line->menu_item_size_id)->toBe($large->id);
    expect($line->size_name_ar)->toBe('كبير');
    expect($line->item_name_ar)->toBe('بيتزا - كبير');
});

it('uses the default size when the line does not name one', function (): void {
    $pizza = createSizedPizza($this);

    $line = placeSizedOrder($this, ['menu_item_id' => $pizza->id])->items->first();

    expect((float) $line->unit_price)->toBe(80.0);
    expect($line->menu_item_size_id)->toBe(sizeNamed($pizza, 'وسط')->id);
});

it('rejects a size from another item or an unavailable size', function (): void {
    $pizza = createSizedPizza($this);
    $other = MenuItem::factory()->create(['tenant_id' => $this->tenant->id, 'category_id' => $this->category->id]);
    $foreign = $other->sizes()->create(['name_ar' => 'كبير', 'price' => 10]);
    $small = sizeNamed($pizza, 'صغير');
    $small->update(['is_available' => false]);

    foreach ([$foreign->id, $small->id] as $sizeId) {
        $this->withToken($this->token)
            ->postJson('/api/v1/orders', [
                'branch_id' => $this->branch->id,
                'channel' => 'dine_in',
                'items' => [['menu_item_id' => $pizza->id, 'menu_item_size_id' => $sizeId, 'quantity' => 1]],
            ])
            ->assertUnprocessable();
    }
});

it('shifts every size by the branch price override', function (): void {
    $pizza = createSizedPizza($this);

    MenuBranchItemOverride::query()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'menu_item_id' => $pizza->id,
        'is_available' => true,
        'price' => 90,
    ]);

    $line = placeSizedOrder($this, ['menu_item_id' => $pizza->id, 'menu_item_size_id' => sizeNamed($pizza, 'كبير')->id])
        ->items->first();

    expect((float) $line->unit_price)->toBe(110.0);
});

it('deducts the size recipe and falls back to the base recipe', function (): void {
    $pizza = createSizedPizza($this);
    $large = sizeNamed($pizza, 'كبير');
    $dough = InventoryStock::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'current_stock' => 10,
    ]);

    $this->withToken($this->token)
        ->putJson("/api/v1/menu/items/{$pizza->id}/recipe", [
            'lines' => [['ingredient_id' => $dough->ingredient_id, 'quantity' => 0.2]],
        ])
        ->assertOk();

    $this->withToken($this->token)
        ->putJson("/api/v1/menu/items/{$pizza->id}/recipe", [
            'menu_item_size_id' => $large->id,
            'lines' => [['ingredient_id' => $dough->ingredient_id, 'quantity' => 0.5]],
        ])
        ->assertOk()
        ->assertJsonPath('data.menu_item_size_id', $large->id)
        ->assertJsonPath('data.inherits_base_recipe', false);

    $this->withToken($this->token)
        ->getJson("/api/v1/menu/items/{$pizza->id}/recipe?menu_item_size_id=".sizeNamed($pizza, 'صغير')->id)
        ->assertOk()
        ->assertJsonPath('data.inherits_base_recipe', true)
        ->assertJsonPath('data.menu_price', 60);

    $largeOrder = placeSizedOrder($this, ['menu_item_id' => $pizza->id, 'menu_item_size_id' => $large->id]);
    app(StockService::class)->deductForOrder($largeOrder);
    expect((float) $dough->fresh()->current_stock)->toBe(9.5);

    $mediumOrder = placeSizedOrder($this, ['menu_item_id' => $pizza->id]);
    app(StockService::class)->deductForOrder($mediumOrder);
    expect((float) $dough->fresh()->current_stock)->toBe(9.3);
});

it('lets packages offer specific sizes and pin a size on a fixed slot', function (): void {
    $pizza = createSizedPizza($this);
    $large = sizeNamed($pizza, 'كبير');
    $small = sizeNamed($pizza, 'صغير');
    $cola = MenuItem::factory()->create([
        'tenant_id' => $this->tenant->id,
        'category_id' => $this->category->id,
        'name_ar' => 'كولا',
    ]);
    $colaLarge = $cola->sizes()->create(['name_ar' => 'لتر', 'price' => 25]);
    $cola->sizes()->create(['name_ar' => 'علبة', 'price' => 15, 'is_default' => true]);

    $packageId = $this->withToken($this->token)
        ->postJson('/api/v1/menu/packages', [
            'category_id' => $this->category->id,
            'name_ar' => 'وجبة بيتزا',
            'price' => 120,
            'slots' => [
                [
                    'type' => 'choice',
                    'name_ar' => 'اختار الحجم',
                    'options' => [
                        ['menu_item_id' => $pizza->id, 'menu_item_size_id' => $small->id],
                        ['menu_item_id' => $pizza->id, 'menu_item_size_id' => $large->id, 'extra_price' => 30],
                    ],
                ],
                ['type' => 'fixed', 'menu_item_id' => $cola->id, 'menu_item_size_id' => $colaLarge->id],
            ],
        ])
        ->assertCreated()
        ->json('data.id');

    $choiceSlotId = $this->withToken($this->token)
        ->getJson("/api/v1/menu/packages/{$packageId}")
        ->json('data.slots.0.id');

    $order = placeSizedOrder($this, [
        'package_id' => $packageId,
        'selections' => [
            ['slot_id' => $choiceSlotId, 'menu_item_id' => $pizza->id, 'menu_item_size_id' => $large->id],
        ],
    ]);

    $parent = $order->items->firstWhere('line_type', OrderItem::LINE_PACKAGE);
    $components = $order->items->where('line_type', OrderItem::LINE_COMPONENT)->keyBy('menu_item_id');

    expect((float) $parent->unit_price)->toBe(150.0);
    expect($components[$pizza->id]->menu_item_size_id)->toBe($large->id);
    expect($components[$pizza->id]->item_name_ar)->toBe('بيتزا - كبير');
    expect($components[$cola->id]->menu_item_size_id)->toBe($colaLarge->id);
    expect($parent->selections[0]['menu_item_size_ids'])->toBe([$large->id]);
});

it('blocks removing a size that a package still uses', function (): void {
    $pizza = createSizedPizza($this);
    $large = sizeNamed($pizza, 'كبير');

    $this->withToken($this->token)
        ->postJson('/api/v1/menu/packages', [
            'category_id' => $this->category->id,
            'name_ar' => 'وجبة',
            'price' => 100,
            'slots' => [['type' => 'fixed', 'menu_item_id' => $pizza->id, 'menu_item_size_id' => $large->id]],
        ])
        ->assertCreated();

    $this->withToken($this->token)
        ->putJson("/api/v1/menu/items/{$pizza->id}", [
            'sizes' => [['name_ar' => 'وسط', 'price' => 80]],
        ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.code', 'MENU_ITEM_VALIDATION_FAILED');

    expect($large->fresh())->not->toBeNull();
});
