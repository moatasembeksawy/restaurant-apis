<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Delivery\Customers\Models\Customer;
use App\Modules\Delivery\Customers\Models\CustomerAddress;
use App\Modules\POS\Menu\Models\MenuCategory;
use App\Modules\POS\Menu\Models\MenuItem;
use App\Modules\POS\Orders\Events\OrderPlaced;
use App\Modules\POS\Orders\Models\Order;
use App\Modules\POS\Orders\Models\OrderItem;
use App\Modules\POS\Tables\Models\FloorTable;
use App\Modules\Tenant\Districts\Models\District;
use App\Modules\Tenant\Models\Branch;
use App\Modules\Tenant\Models\Tenant;
use Illuminate\Support\Facades\Event;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create([
        'plan' => 'pro',
        'status' => 'active',
    ]);

    $this->branch = Branch::factory()->create([
        'tenant_id' => $this->tenant->id,
        'is_default' => true,
    ]);

    $this->waiter = User::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'role' => 'waiter',
        'is_active' => true,
    ]);

    $this->category = MenuCategory::factory()->create([
        'tenant_id' => $this->tenant->id,
    ]);

    $this->menuItem = MenuItem::factory()->create([
        'tenant_id' => $this->tenant->id,
        'category_id' => $this->category->id,
        'price' => 50.00,
        'is_available' => true,
    ]);

    $this->table = FloorTable::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'status' => 'free',
    ]);

    // Bind tenant to app container and use Sanctum token
    app()->instance('tenant', $this->tenant);
    $this->token = $this->waiter->createToken('test', ['orders:create', 'orders:update', 'menu:read', 'tables:*'])->plainTextToken;
});

it('allows a waiter to place an order', function (): void {
    $this->withToken($this->token)
        ->postJson('/api/v1/orders', [
            'branch_id' => $this->branch->id,
            'floor_table_id' => $this->table->id,
            'channel' => 'dine_in',
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 2],
            ],
        ])
        ->assertCreated()
        ->assertJsonStructure([
            'data' => ['id', 'status', 'total', 'items', 'payment'],
        ])
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.payment', null);

    // Table should now be occupied
    expect($this->table->fresh()->status)->toBe('occupied');
    expect(Order::query()->latest('id')->first()->fulfillment_type)->toBe('dine_in');
});

it('places an order even when the kitchen websocket is down', function (): void {
    Event::listen(OrderPlaced::class, function (): void {
        throw new RuntimeException('Pusher error: cURL error 7: Failed to connect to localhost:8080');
    });

    $this->withToken($this->token)
        ->postJson('/api/v1/orders', [
            'branch_id' => $this->branch->id,
            'floor_table_id' => $this->table->id,
            'channel' => 'dine_in',
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 1],
            ],
        ])
        ->assertCreated()
        ->assertJsonPath('data.status', 'active');

    expect(Order::query()->count())->toBe(1);
});

it('attaches a customer when placing an order', function (): void {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

    $this->withToken($this->token)
        ->postJson('/api/v1/orders', [
            'branch_id' => $this->branch->id,
            'floor_table_id' => $this->table->id,
            'channel' => 'dine_in',
            'customer_id' => $customer->id,
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 1],
            ],
        ])
        ->assertCreated()
        ->assertJsonPath('data.customer_id', $customer->id);
});

it('rejects a missing customer_id instead of failing on insert', function (): void {
    $this->withToken($this->token)
        ->postJson('/api/v1/orders', [
            'branch_id' => $this->branch->id,
            'channel' => 'dine_in',
            'customer_id' => 999_999,
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 1],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.code', 'VALIDATION_ERROR')
        ->assertJsonPath('errors.0.field', 'customer_id');
});

it('rejects a customer from another tenant', function (): void {
    $foreignCustomer = Customer::factory()->create();

    $this->withToken($this->token)
        ->postJson('/api/v1/orders', [
            'branch_id' => $this->branch->id,
            'channel' => 'dine_in',
            'customer_id' => $foreignCustomer->id,
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 1],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.code', 'ORDER_VALIDATION_FAILED');
});

it('creates a takeaway order when staff sets fulfillment_type', function (): void {
    $response = $this->withToken($this->token)
        ->postJson('/api/v1/orders', [
            'branch_id' => $this->branch->id,
            'channel' => 'dine_in',
            'fulfillment_type' => 'takeaway',
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 1],
            ],
        ]);

    $response->assertCreated()
        ->assertJsonPath('data.fulfillment_type', 'takeaway');
});

it('calculates order total correctly', function (): void {
    $response = $this->withToken($this->token)
        ->postJson('/api/v1/orders', [
            'branch_id' => $this->branch->id,
            'channel' => 'dine_in',
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 3],
            ],
        ]);

    $response->assertCreated();
    expect((float) $response->json('data.total'))->toBe(150.0); // 3 × 50
});

it('applies tenant tax and dine-in service charge to the order total', function (): void {
    $this->tenant->update([
        'tax_rate' => 14,
        'service_charge_rate' => 12,
        'service_charge_applies_to' => ['dine_in'],
    ]);
    app()->instance('tenant', $this->tenant->fresh());

    $response = $this->withToken($this->token)
        ->postJson('/api/v1/orders', [
            'branch_id' => $this->branch->id,
            'floor_table_id' => $this->table->id,
            'channel' => 'dine_in',
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 2],
            ],
        ]);

    $response->assertCreated();
    expect((float) $response->json('data.subtotal'))->toBe(100.0);
    expect((float) $response->json('data.service_charge'))->toBe(12.0);
    expect((float) $response->json('data.tax'))->toBe(15.68);
    expect((float) $response->json('data.total'))->toBe(127.68);
});

it('skips service charge on takeaway when settings apply only to dine-in', function (): void {
    $this->tenant->update([
        'tax_rate' => 14,
        'service_charge_rate' => 12,
        'service_charge_applies_to' => ['dine_in'],
    ]);
    app()->instance('tenant', $this->tenant->fresh());

    $response = $this->withToken($this->token)
        ->postJson('/api/v1/orders', [
            'branch_id' => $this->branch->id,
            'channel' => 'dine_in',
            'fulfillment_type' => 'takeaway',
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 2],
            ],
        ]);

    $response->assertCreated();
    expect((float) $response->json('data.service_charge'))->toBe(0.0);
    expect((float) $response->json('data.tax'))->toBe(14.0);
    expect((float) $response->json('data.total'))->toBe(114.0);
});

it('skips tax on takeaway when settings apply only to dine-in', function (): void {
    $this->tenant->update([
        'tax_rate' => 14,
        'tax_rate_applies_to' => ['dine_in'],
        'service_charge_rate' => 0,
    ]);
    app()->instance('tenant', $this->tenant->fresh());

    $response = $this->withToken($this->token)
        ->postJson('/api/v1/orders', [
            'branch_id' => $this->branch->id,
            'channel' => 'dine_in',
            'fulfillment_type' => 'takeaway',
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 2],
            ],
        ]);

    $response->assertCreated();
    expect((float) $response->json('data.tax'))->toBe(0.0);
    expect((float) $response->json('data.total'))->toBe(100.0);
});

it('uses branch tax override instead of tenant tax', function (): void {
    $this->tenant->update(['tax_rate' => 14, 'service_charge_rate' => 0]);
    $this->branch->update(['tax_rate' => 0]);
    app()->instance('tenant', $this->tenant->fresh());

    $response = $this->withToken($this->token)
        ->postJson('/api/v1/orders', [
            'branch_id' => $this->branch->id,
            'channel' => 'dine_in',
            'fulfillment_type' => 'takeaway',
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 2],
            ],
        ]);

    $response->assertCreated();
    expect((float) $response->json('data.tax'))->toBe(0.0);
    expect((float) $response->json('data.total'))->toBe(100.0);
});

it('allows adding items to an active order', function (): void {
    $order = Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'waiter_id' => $this->waiter->id,
        'status' => 'active',
    ]);

    $this->withToken($this->token)
        ->postJson("/api/v1/orders/{$order->id}/items", [
            'menu_item_id' => $this->menuItem->id,
            'quantity' => 1,
        ])
        ->assertCreated()
        ->assertJsonPath('data.status', 'pending');
});

it('allows adding items to a ready order and reopens it for the kitchen', function (): void {
    $order = Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'waiter_id' => $this->waiter->id,
        'status' => 'ready',
        'subtotal' => 50.00,
        'total' => 50.00,
    ]);

    $this->withToken($this->token)
        ->postJson("/api/v1/orders/{$order->id}/items", [
            'menu_item_id' => $this->menuItem->id,
            'quantity' => 1,
            'notes' => 'extra drink',
        ])
        ->assertCreated()
        ->assertJsonPath('data.status', 'pending');

    expect($order->fresh()->status)->toBe('cooking');
    expect((float) $order->fresh()->total)->toBe(50.0);
});

it('allows adding items to a cooking order', function (): void {
    $order = Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'waiter_id' => $this->waiter->id,
        'status' => 'cooking',
    ]);

    $this->withToken($this->token)
        ->postJson("/api/v1/orders/{$order->id}/items", [
            'menu_item_id' => $this->menuItem->id,
            'quantity' => 2,
        ])
        ->assertCreated()
        ->assertJsonPath('data.status', 'pending');

    expect($order->fresh()->status)->toBe('cooking');
});

it('rejects adding items to a paid order', function (): void {
    $order = Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'status' => 'paid',
    ]);

    $this->withToken($this->token)
        ->postJson("/api/v1/orders/{$order->id}/items", [
            'menu_item_id' => $this->menuItem->id,
            'quantity' => 1,
        ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.code', 'ORDER_NOT_EDITABLE');
});

it('allows updating quantity on a pending order item', function (): void {
    $order = Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'status' => 'active',
    ]);

    $item = OrderItem::create([
        'order_id' => $order->id,
        'menu_item_id' => $this->menuItem->id,
        'item_name_ar' => $this->menuItem->name_ar,
        'unit_price' => 50.00,
        'quantity' => 1,
        'subtotal' => 50.00,
        'status' => 'pending',
    ]);

    $this->withToken($this->token)
        ->patchJson("/api/v1/orders/{$order->id}/items/{$item->id}", [
            'quantity' => 3,
            'notes' => 'extra spicy',
        ])
        ->assertOk()
        ->assertJsonPath('data.quantity', 3)
        ->assertJsonPath('data.notes', 'extra spicy');

    expect((float) $item->fresh()->subtotal)->toBe(150.0);
    expect((float) $order->fresh()->total)->toBe(150.0);
});

it('reopens a ready order when pending item quantity increases', function (): void {
    $order = Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'status' => 'ready',
    ]);

    $item = OrderItem::create([
        'order_id' => $order->id,
        'menu_item_id' => $this->menuItem->id,
        'item_name_ar' => $this->menuItem->name_ar,
        'unit_price' => 50.00,
        'quantity' => 1,
        'subtotal' => 50.00,
        'status' => 'pending',
    ]);

    $this->withToken($this->token)
        ->patchJson("/api/v1/orders/{$order->id}/items/{$item->id}", [
            'quantity' => 2,
        ])
        ->assertOk();

    expect($order->fresh()->status)->toBe('cooking');
});

it('allows updating quantity on a ready item and sends it back to the kitchen', function (): void {
    $order = Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'status' => 'ready',
    ]);

    $item = OrderItem::create([
        'order_id' => $order->id,
        'menu_item_id' => $this->menuItem->id,
        'item_name_ar' => $this->menuItem->name_ar,
        'unit_price' => 50.00,
        'quantity' => 1,
        'subtotal' => 50.00,
        'status' => 'ready',
        'cooked_at' => now(),
    ]);

    $this->withToken($this->token)
        ->patchJson("/api/v1/orders/{$order->id}/items/{$item->id}", [
            'quantity' => 2,
        ])
        ->assertOk()
        ->assertJsonPath('data.quantity', 2)
        ->assertJsonPath('data.status', 'pending');

    expect($item->fresh()->cooked_at)->toBeNull();
    expect($order->fresh()->status)->toBe('cooking');
});

it('rejects updating quantity on a cooking item', function (): void {
    $order = Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'status' => 'cooking',
    ]);

    $item = OrderItem::create([
        'order_id' => $order->id,
        'menu_item_id' => $this->menuItem->id,
        'item_name_ar' => $this->menuItem->name_ar,
        'unit_price' => 50.00,
        'quantity' => 1,
        'subtotal' => 50.00,
        'status' => 'cooking',
    ]);

    $this->withToken($this->token)
        ->patchJson("/api/v1/orders/{$order->id}/items/{$item->id}", [
            'quantity' => 2,
        ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.code', 'ITEM_NOT_EDITABLE');
});

it('allows removing a pending late-add from a cooking order', function (): void {
    $order = Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'status' => 'cooking',
    ]);

    $item = OrderItem::create([
        'order_id' => $order->id,
        'menu_item_id' => $this->menuItem->id,
        'item_name_ar' => $this->menuItem->name_ar,
        'unit_price' => 50.00,
        'quantity' => 1,
        'subtotal' => 50.00,
        'status' => 'pending',
    ]);

    $this->withToken($this->token)
        ->deleteJson("/api/v1/orders/{$order->id}/items/{$item->id}")
        ->assertNoContent();
});

it('rejects removing a cooked item from a ready order', function (): void {
    $order = Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'status' => 'ready',
    ]);

    $item = OrderItem::create([
        'order_id' => $order->id,
        'menu_item_id' => $this->menuItem->id,
        'item_name_ar' => $this->menuItem->name_ar,
        'unit_price' => 50.00,
        'quantity' => 1,
        'subtotal' => 50.00,
        'status' => 'ready',
    ]);

    $this->withToken($this->token)
        ->deleteJson("/api/v1/orders/{$order->id}/items/{$item->id}")
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.code', 'ITEM_NOT_EDITABLE');
});

it('updates an order channel, table, and notes', function (): void {
    $order = Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'floor_table_id' => $this->table->id,
        'channel' => 'dine_in',
        'fulfillment_type' => 'dine_in',
        'status' => 'active',
    ]);
    $this->table->update(['status' => 'occupied']);

    $otherTable = FloorTable::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'status' => 'free',
    ]);

    $this->withToken($this->token)
        ->patchJson("/api/v1/orders/{$order->id}", [
            'channel' => 'qr',
            'floor_table_id' => $otherTable->id,
            'notes' => 'Moved to window',
        ])
        ->assertOk()
        ->assertJsonPath('data.channel', 'qr')
        ->assertJsonPath('data.floor_table_id', $otherTable->id)
        ->assertJsonPath('data.fulfillment_type', 'dine_in')
        ->assertJsonPath('data.notes', 'Moved to window');

    expect($this->table->fresh()->status)->toBe('free');
    expect($otherTable->fresh()->status)->toBe('occupied');
});

it('converts a dine-in order to takeaway and frees the table', function (): void {
    $order = Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'floor_table_id' => $this->table->id,
        'channel' => 'dine_in',
        'fulfillment_type' => 'dine_in',
        'status' => 'active',
    ]);
    $this->table->update(['status' => 'occupied']);

    $this->withToken($this->token)
        ->patchJson("/api/v1/orders/{$order->id}", [
            'fulfillment_type' => 'takeaway',
        ])
        ->assertOk()
        ->assertJsonPath('data.fulfillment_type', 'takeaway')
        ->assertJsonPath('data.floor_table_id', null);

    expect($this->table->fresh()->status)->toBe('free');
});

it('converts an order to delivery when an address is provided', function (): void {
    $order = Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'floor_table_id' => $this->table->id,
        'channel' => 'dine_in',
        'fulfillment_type' => 'dine_in',
        'status' => 'cooking',
    ]);
    $this->table->update(['status' => 'occupied']);

    $this->withToken($this->token)
        ->patchJson("/api/v1/orders/{$order->id}", [
            'channel' => 'own_delivery',
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'Nasr City',
            'delivery_fee' => 20,
        ])
        ->assertOk()
        ->assertJsonPath('data.channel', 'own_delivery')
        ->assertJsonPath('data.fulfillment_type', 'delivery')
        ->assertJsonPath('data.delivery_address', 'Nasr City')
        ->assertJsonPath('data.delivery_status', 'pending')
        ->assertJsonPath('data.floor_table_id', null);

    expect((float) $order->fresh()->delivery_fee)->toBe(20.0);
    expect($this->table->fresh()->status)->toBe('free');
});

it('includes delivery_fee in the order total', function (): void {
    $response = $this->withToken($this->token)
        ->postJson('/api/v1/orders', [
            'branch_id' => $this->branch->id,
            'channel' => 'own_delivery',
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'Nasr City',
            'delivery_fee' => 15.50,
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 2],
            ],
        ]);

    $response->assertCreated()
        ->assertJsonPath('data.fulfillment_type', 'delivery');

    expect((float) $response->json('data.delivery_fee'))->toBe(15.5);
    expect((float) $response->json('data.subtotal'))->toBe(100.0);
    expect((float) $response->json('data.total'))->toBe(115.5);
});

it('updates delivery_fee on an open delivery order', function (): void {
    $order = Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'channel' => 'own_delivery',
        'fulfillment_type' => 'delivery',
        'delivery_address' => 'Nasr City',
        'delivery_fee' => 10.00,
        'subtotal' => 50.00,
        'total' => 60.00,
        'status' => 'active',
    ]);

    OrderItem::create([
        'order_id' => $order->id,
        'menu_item_id' => $this->menuItem->id,
        'item_name_ar' => $this->menuItem->name_ar,
        'unit_price' => 50.00,
        'quantity' => 1,
        'subtotal' => 50.00,
        'status' => 'pending',
    ]);

    $this->withToken($this->token)
        ->patchJson("/api/v1/orders/{$order->id}", [
            'delivery_fee' => 25,
        ])
        ->assertOk();

    expect((float) $order->fresh()->delivery_fee)->toBe(25.0);
    expect((float) $order->fresh()->total)->toBe(75.0);
});

it('clears delivery_fee when converting a delivery order to takeaway', function (): void {
    $order = Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'channel' => 'own_delivery',
        'fulfillment_type' => 'delivery',
        'delivery_address' => 'Nasr City',
        'delivery_fee' => 20.00,
        'subtotal' => 50.00,
        'total' => 70.00,
        'status' => 'active',
    ]);

    OrderItem::create([
        'order_id' => $order->id,
        'menu_item_id' => $this->menuItem->id,
        'item_name_ar' => $this->menuItem->name_ar,
        'unit_price' => 50.00,
        'quantity' => 1,
        'subtotal' => 50.00,
        'status' => 'pending',
    ]);

    $this->withToken($this->token)
        ->patchJson("/api/v1/orders/{$order->id}", [
            'fulfillment_type' => 'takeaway',
            'channel' => 'dine_in',
        ])
        ->assertOk()
        ->assertJsonPath('data.fulfillment_type', 'takeaway');

    expect((float) $order->fresh()->delivery_fee)->toBe(0.0);
    expect((float) $order->fresh()->total)->toBe(50.0);
});

it('rejects delivery_fee on a dine-in order', function (): void {
    $this->withToken($this->token)
        ->postJson('/api/v1/orders', [
            'branch_id' => $this->branch->id,
            'floor_table_id' => $this->table->id,
            'channel' => 'dine_in',
            'delivery_fee' => 10,
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 1],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.code', 'ORDER_VALIDATION_FAILED');
});

it('attaches a customer when updating an order', function (): void {
    $order = Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'status' => 'active',
        'channel' => 'dine_in',
        'fulfillment_type' => 'takeaway',
    ]);
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

    $this->withToken($this->token)
        ->patchJson("/api/v1/orders/{$order->id}", [
            'customer_id' => $customer->id,
        ])
        ->assertOk()
        ->assertJsonPath('data.customer_id', $customer->id);
});

it('rejects delivery updates without an address', function (): void {
    $order = Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'status' => 'active',
        'channel' => 'dine_in',
        'fulfillment_type' => 'takeaway',
    ]);

    $this->withToken($this->token)
        ->patchJson("/api/v1/orders/{$order->id}", [
            'fulfillment_type' => 'delivery',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.code', 'ORDER_VALIDATION_FAILED');
});

it('rejects updating a paid order', function (): void {
    $order = Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'status' => 'paid',
        'channel' => 'dine_in',
        'fulfillment_type' => 'dine_in',
    ]);

    $this->withToken($this->token)
        ->patchJson("/api/v1/orders/{$order->id}", [
            'notes' => 'too late',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.code', 'ORDER_NOT_EDITABLE');
});

it('rejects a table from another branch', function (): void {
    $order = Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'status' => 'active',
        'channel' => 'dine_in',
        'fulfillment_type' => 'takeaway',
    ]);

    $otherBranch = Branch::factory()->create(['tenant_id' => $this->tenant->id]);
    $foreignTable = FloorTable::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $otherBranch->id,
        'status' => 'free',
    ]);

    $this->withToken($this->token)
        ->patchJson("/api/v1/orders/{$order->id}", [
            'floor_table_id' => $foreignTable->id,
        ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.code', 'ORDER_VALIDATION_FAILED');
});

it('validates order status transitions', function (): void {
    $order = Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'status' => 'pending',
    ]);

    // Cannot jump from pending to paid
    $this->withToken($this->token)
        ->patchJson("/api/v1/orders/{$order->id}/status", ['status' => 'paid'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.code', 'INVALID_STATUS_TRANSITION');
});

it('frees the table when its order is cancelled', function (): void {
    $order = Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'floor_table_id' => $this->table->id,
        'channel' => 'dine_in',
        'fulfillment_type' => 'dine_in',
        'status' => 'active',
    ]);
    $this->table->update(['status' => 'occupied']);

    $this->withToken($this->token)
        ->patchJson("/api/v1/orders/{$order->id}/status", ['status' => 'cancelled'])
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');

    expect($this->table->fresh()->status)->toBe('free');
});

it('keeps the table occupied when another open order remains after cancel', function (): void {
    $order = Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'floor_table_id' => $this->table->id,
        'channel' => 'dine_in',
        'fulfillment_type' => 'dine_in',
        'status' => 'active',
    ]);
    Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'floor_table_id' => $this->table->id,
        'channel' => 'dine_in',
        'fulfillment_type' => 'dine_in',
        'status' => 'cooking',
    ]);
    $this->table->update(['status' => 'occupied']);

    $this->withToken($this->token)
        ->patchJson("/api/v1/orders/{$order->id}/status", ['status' => 'cancelled'])
        ->assertOk();

    expect($this->table->fresh()->status)->toBe('occupied');
});

it('blocks cross-tenant order access', function (): void {
    $otherTenant = Tenant::factory()->create(['status' => 'active']);
    $otherOrder = Order::factory()->create([
        'tenant_id' => $otherTenant->id,
        'branch_id' => $this->branch->id,
        'status' => 'active',
    ]);

    $this->withToken($this->token)
        ->getJson("/api/v1/orders/{$otherOrder->id}")
        ->assertNotFound();
});

it('applies the district delivery fee when a district is chosen', function (): void {
    $district = District::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'name' => 'الدقي',
        'delivery_fee' => 20,
    ]);

    $response = $this->withToken($this->token)
        ->postJson('/api/v1/orders', [
            'branch_id' => $this->branch->id,
            'channel' => 'own_delivery',
            'fulfillment_type' => 'delivery',
            'delivery_address' => '١٢ شارع التحرير',
            'district_id' => $district->id,
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 2],
            ],
        ])
        ->assertCreated()
        ->assertJsonPath('data.district_id', $district->id)
        ->assertJsonPath('data.district_delivery_fee', 20);

    expect((float) $response->json('data.delivery_fee'))->toBe(20.0);
    expect((float) $response->json('data.total'))->toBe(120.0);
});

it('applies the address district fee when a customer address is chosen', function (): void {
    $district = District::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'delivery_fee' => 18,
    ]);
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $address = CustomerAddress::factory()->create([
        'tenant_id' => $this->tenant->id,
        'customer_id' => $customer->id,
        'district_id' => $district->id,
        'address' => '٤٤ عباس العقاد',
        'is_default' => true,
    ]);

    $response = $this->withToken($this->token)
        ->postJson('/api/v1/orders', [
            'branch_id' => $this->branch->id,
            'channel' => 'own_delivery',
            'fulfillment_type' => 'delivery',
            'customer_address_id' => $address->id,
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 1],
            ],
        ])
        ->assertCreated()
        ->assertJsonPath('data.customer_id', $customer->id)
        ->assertJsonPath('data.customer_address_id', $address->id)
        ->assertJsonPath('data.delivery_address', '٤٤ عباس العقاد')
        ->assertJsonPath('data.district_id', $district->id);

    expect((float) $response->json('data.delivery_fee'))->toBe(18.0);
    expect((float) $response->json('data.total'))->toBe(68.0);
});

it('allows overriding the district delivery fee', function (): void {
    $district = District::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'delivery_fee' => 20,
    ]);

    $response = $this->withToken($this->token)
        ->postJson('/api/v1/orders', [
            'branch_id' => $this->branch->id,
            'channel' => 'own_delivery',
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'Nasr City',
            'district_id' => $district->id,
            'delivery_fee' => 5,
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 1],
            ],
        ])
        ->assertCreated();

    expect((float) $response->json('data.delivery_fee'))->toBe(5.0);
    expect((float) $response->json('data.district_delivery_fee'))->toBe(20.0);
    expect((float) $response->json('data.total'))->toBe(55.0);
});

it('updates the delivery fee when the district is changed on an open order', function (): void {
    $dokki = District::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'name' => 'الدقي',
        'delivery_fee' => 15,
    ]);
    $nasr = District::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'name' => 'مدينة نصر',
        'delivery_fee' => 28,
    ]);

    $order = Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'channel' => 'own_delivery',
        'fulfillment_type' => 'delivery',
        'delivery_address' => 'Nasr City',
        'district_id' => $dokki->id,
        'delivery_fee' => 15,
        'subtotal' => 50.00,
        'total' => 65.00,
        'status' => 'active',
    ]);

    OrderItem::create([
        'order_id' => $order->id,
        'menu_item_id' => $this->menuItem->id,
        'item_name_ar' => $this->menuItem->name_ar,
        'unit_price' => 50.00,
        'quantity' => 1,
        'subtotal' => 50.00,
        'status' => 'pending',
    ]);

    $this->withToken($this->token)
        ->patchJson("/api/v1/orders/{$order->id}", [
            'district_id' => $nasr->id,
        ])
        ->assertOk()
        ->assertJsonPath('data.district_id', $nasr->id);

    expect((float) $order->fresh()->delivery_fee)->toBe(28.0);
    expect((float) $order->fresh()->total)->toBe(78.0);
});

it('uses the ordering branch fee when the address district belongs to another branch', function (): void {
    $otherBranch = Branch::factory()->create([
        'tenant_id' => $this->tenant->id,
        'is_default' => false,
    ]);

    $cairoDokki = District::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $otherBranch->id,
        'name' => 'الدقي',
        'delivery_fee' => 40,
    ]);
    $thisBranchDokki = District::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'name' => 'الدقي',
        'delivery_fee' => 12,
    ]);

    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $address = CustomerAddress::factory()->create([
        'tenant_id' => $this->tenant->id,
        'customer_id' => $customer->id,
        'district_id' => $cairoDokki->id,
        'address' => '١٢ شارع التحرير',
        'is_default' => true,
    ]);

    $response = $this->withToken($this->token)
        ->postJson('/api/v1/orders', [
            'branch_id' => $this->branch->id,
            'channel' => 'own_delivery',
            'fulfillment_type' => 'delivery',
            'customer_address_id' => $address->id,
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 1],
            ],
        ])
        ->assertCreated()
        ->assertJsonPath('data.district_id', $thisBranchDokki->id);

    expect((float) $response->json('data.delivery_fee'))->toBe(12.0);
});

it('rejects a district from another branch on an order', function (): void {
    $otherBranch = Branch::factory()->create([
        'tenant_id' => $this->tenant->id,
        'is_default' => false,
    ]);
    $otherDistrict = District::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $otherBranch->id,
        'name' => 'المعادي',
        'delivery_fee' => 50,
    ]);

    $this->withToken($this->token)
        ->postJson('/api/v1/orders', [
            'branch_id' => $this->branch->id,
            'channel' => 'own_delivery',
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'المعادي',
            'district_id' => $otherDistrict->id,
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 1],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.code', 'ORDER_VALIDATION_FAILED');
});

it('filters orders by customer phone', function (): void {
    $match = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
        'phone' => '01098765432',
        'name' => 'محمود',
    ]);
    $other = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
        'phone' => '01111111111',
        'name' => 'سارة',
    ]);

    $matchedOrder = Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'customer_id' => $match->id,
        'channel' => 'own_delivery',
        'fulfillment_type' => 'delivery',
    ]);
    Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'customer_id' => $other->id,
        'channel' => 'own_delivery',
        'fulfillment_type' => 'delivery',
    ]);
    Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'customer_id' => null,
        'channel' => 'dine_in',
    ]);

    $response = $this->withToken($this->token)
        ->getJson('/api/v1/orders?phone=010987')
        ->assertOk();

    expect($response->json('data'))->toHaveCount(1)
        ->and($response->json('data.0.id'))->toBe($matchedOrder->id)
        ->and($response->json('data.0.customer.phone'))->toBe('+201098765432');
});

it('filters orders by customer name', function (): void {
    $match = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
        'phone' => '01098765432',
        'name' => 'أحمد محمود',
    ]);
    $other = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
        'phone' => '01111111111',
        'name' => 'سارة علي',
    ]);

    $matchedOrder = Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'customer_id' => $match->id,
        'channel' => 'own_delivery',
        'fulfillment_type' => 'delivery',
    ]);
    Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'customer_id' => $other->id,
        'channel' => 'own_delivery',
        'fulfillment_type' => 'delivery',
    ]);

    $response = $this->withToken($this->token)
        ->getJson('/api/v1/orders?customer_name='.urlencode('محمود'))
        ->assertOk();

    expect($response->json('data'))->toHaveCount(1)
        ->and($response->json('data.0.id'))->toBe($matchedOrder->id)
        ->and($response->json('data.0.customer.name'))->toBe('أحمد محمود');
});

it('filters orders by rider', function (): void {
    $rider = User::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'role' => 'rider',
        'is_active' => true,
        'name' => 'كريم',
    ]);
    $otherRider = User::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'role' => 'rider',
        'is_active' => true,
    ]);

    $matchedOrder = Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'channel' => 'own_delivery',
        'fulfillment_type' => 'delivery',
        'rider_id' => $rider->id,
        'delivery_status' => 'assigned',
    ]);
    Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'channel' => 'own_delivery',
        'fulfillment_type' => 'delivery',
        'rider_id' => $otherRider->id,
        'delivery_status' => 'assigned',
    ]);
    Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'channel' => 'own_delivery',
        'fulfillment_type' => 'delivery',
        'rider_id' => null,
        'delivery_status' => 'pending',
    ]);

    $response = $this->withToken($this->token)
        ->getJson('/api/v1/orders?rider_id='.$rider->id)
        ->assertOk();

    expect($response->json('data'))->toHaveCount(1)
        ->and($response->json('data.0.id'))->toBe($matchedOrder->id)
        ->and($response->json('data.0.rider_id'))->toBe($rider->id)
        ->and($response->json('data.0.rider.id'))->toBe($rider->id)
        ->and($response->json('data.0.rider.name'))->toBe('كريم');
});

it('filters orders that have a rider assigned', function (): void {
    $rider = User::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'role' => 'rider',
        'is_active' => true,
    ]);

    $assignedOrder = Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'channel' => 'own_delivery',
        'fulfillment_type' => 'delivery',
        'rider_id' => $rider->id,
        'delivery_status' => 'assigned',
    ]);
    $unassignedOrder = Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'channel' => 'own_delivery',
        'fulfillment_type' => 'delivery',
        'rider_id' => null,
        'delivery_status' => 'pending',
    ]);

    $withRider = $this->withToken($this->token)
        ->getJson('/api/v1/orders?has_rider=1')
        ->assertOk();

    expect($withRider->json('data'))->toHaveCount(1)
        ->and($withRider->json('data.0.id'))->toBe($assignedOrder->id);

    $withoutRider = $this->withToken($this->token)
        ->getJson('/api/v1/orders?has_rider=0')
        ->assertOk();

    expect($withoutRider->json('data'))->toHaveCount(1)
        ->and($withoutRider->json('data.0.id'))->toBe($unassignedOrder->id);
});

it('requires both phone and customer name when both filters are sent', function (): void {
    $ahmed = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
        'phone' => '01098765432',
        'name' => 'أحمد محمود',
    ]);
    $sameName = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
        'phone' => '01111111111',
        'name' => 'أحمد علي',
    ]);

    $matchedOrder = Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'customer_id' => $ahmed->id,
        'channel' => 'own_delivery',
        'fulfillment_type' => 'delivery',
    ]);
    Order::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'customer_id' => $sameName->id,
        'channel' => 'own_delivery',
        'fulfillment_type' => 'delivery',
    ]);

    $response = $this->withToken($this->token)
        ->getJson('/api/v1/orders?phone=010987&customer_name='.urlencode('أحمد'))
        ->assertOk();

    expect($response->json('data'))->toHaveCount(1)
        ->and($response->json('data.0.id'))->toBe($matchedOrder->id);
});

it('applies a fixed discount when a cashier creates an order', function (): void {
    $cashier = User::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'role' => 'cashier',
        'is_active' => true,
    ]);

    $response = $this->withToken($cashier->createToken('test')->plainTextToken)
        ->postJson('/api/v1/orders', [
            'branch_id' => $this->branch->id,
            'channel' => 'dine_in',
            'discount_type' => 'fixed',
            'discount_value' => 20,
            'discount_reason' => 'خصم موظف',
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 2],
            ],
        ])
        ->assertCreated()
        ->assertJsonPath('data.discount_type', 'fixed')
        ->assertJsonPath('data.discount_reason', 'خصم موظف')
        ->assertJsonPath('data.adjustments.0.source', 'manual');

    expect((float) $response->json('data.discount'))->toBe(20.0)
        ->and((float) $response->json('data.total'))->toBe(80.0)
        ->and((float) $response->json('data.adjustments.0.amount'))->toBe(20.0);
});

it('applies a percentage discount to the product subtotal before vat and service', function (): void {
    $this->tenant->update([
        'tax_rate' => 14,
        'service_charge_rate' => 12,
    ]);

    $cashier = User::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'role' => 'cashier',
        'is_active' => true,
    ]);

    $response = $this->withToken($cashier->createToken('test')->plainTextToken)
        ->postJson('/api/v1/orders', [
            'branch_id' => $this->branch->id,
            'channel' => 'dine_in',
            'fulfillment_type' => 'dine_in',
            'discount_type' => 'percentage',
            'discount_value' => 10,
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 2],
            ],
        ])
        ->assertCreated();

    expect((float) $response->json('data.subtotal'))->toBe(100.0)
        ->and((float) $response->json('data.discount'))->toBe(10.0)
        ->and((float) $response->json('data.service_charge'))->toBe(10.8)
        ->and((float) $response->json('data.tax'))->toBe(14.11)
        ->and((float) $response->json('data.total'))->toBe(114.91);
});

it('recomputes a percentage discount after items are added', function (): void {
    $cashier = User::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'role' => 'cashier',
        'is_active' => true,
    ]);
    $token = $cashier->createToken('test')->plainTextToken;

    $created = $this->withToken($token)
        ->postJson('/api/v1/orders', [
            'branch_id' => $this->branch->id,
            'channel' => 'dine_in',
            'discount_type' => 'percentage',
            'discount_value' => 10,
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 1],
            ],
        ])
        ->assertCreated();

    expect((float) $created->json('data.discount'))->toBe(5.0);

    $orderId = $created->json('data.id');

    $this->withToken($token)
        ->postJson("/api/v1/orders/{$orderId}/items", [
            'menu_item_id' => $this->menuItem->id,
            'quantity' => 1,
        ])
        ->assertCreated();

    $updated = $this->withToken($token)
        ->getJson("/api/v1/orders/{$orderId}")
        ->assertOk();

    expect((float) $updated->json('data.subtotal'))->toBe(100.0)
        ->and((float) $updated->json('data.discount'))->toBe(10.0)
        ->and((float) $updated->json('data.total'))->toBe(90.0);
});

it('creates a discounted order without a reason and labels it as a manual discount', function (): void {
    $cashier = User::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'role' => 'cashier',
        'is_active' => true,
    ]);

    $this->withToken($cashier->createToken('test')->plainTextToken)
        ->postJson('/api/v1/orders', [
            'branch_id' => $this->branch->id,
            'channel' => 'dine_in',
            'discount_type' => 'fixed',
            'discount_value' => 5,
            'discount_reason' => null,
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 1],
            ],
        ])
        ->assertCreated()
        ->assertJsonPath('data.discount_reason', null)
        ->assertJsonPath('data.adjustments.0.label', 'Manual discount');
});

it('rejects a percentage discount above 100 on order create', function (): void {
    $cashier = User::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'role' => 'cashier',
        'is_active' => true,
    ]);

    $this->withToken($cashier->createToken('test')->plainTextToken)
        ->postJson('/api/v1/orders', [
            'branch_id' => $this->branch->id,
            'channel' => 'dine_in',
            'discount_type' => 'percentage',
            'discount_value' => 150,
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 1],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.code', 'VALIDATION_ERROR');
});

it('rejects a discount value without a discount type on order create', function (): void {
    $cashier = User::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'role' => 'cashier',
        'is_active' => true,
    ]);

    $this->withToken($cashier->createToken('test')->plainTextToken)
        ->postJson('/api/v1/orders', [
            'branch_id' => $this->branch->id,
            'channel' => 'dine_in',
            'discount_value' => 10,
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 1],
            ],
        ])
        ->assertUnprocessable();

    expect(Order::query()->count())->toBe(0);
});

it('rejects a discount value without a type when the open order has no discount', function (): void {
    $cashier = User::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'role' => 'cashier',
        'is_active' => true,
    ]);
    $token = $cashier->createToken('test')->plainTextToken;

    $orderId = $this->withToken($token)
        ->postJson('/api/v1/orders', [
            'branch_id' => $this->branch->id,
            'channel' => 'dine_in',
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 1],
            ],
        ])
        ->assertCreated()
        ->json('data.id');

    $this->withToken($token)
        ->patchJson("/api/v1/orders/{$orderId}", ['discount_value' => 10])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.code', 'ORDER_VALIDATION_FAILED');
});

it('settles an order discounted at create without resending the discount', function (): void {
    $cashier = User::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'role' => 'cashier',
        'is_active' => true,
    ]);
    $token = $cashier->createToken('test')->plainTextToken;

    $orderId = $this->withToken($token)
        ->postJson('/api/v1/orders', [
            'branch_id' => $this->branch->id,
            'channel' => 'dine_in',
            'discount_type' => 'fixed',
            'discount_value' => 20,
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 2],
            ],
        ])
        ->assertCreated()
        ->json('data.id');

    startCashierShift($cashier);

    $this->withToken($token)
        ->postJson("/api/v1/orders/{$orderId}/pay", [
            'method' => 'cash',
            'amount' => 80,
        ])
        ->assertOk();

    $paid = Order::query()->findOrFail($orderId);

    expect($paid->status)->toBe('paid')
        ->and((float) $paid->discount)->toBe(20.0)
        ->and((float) $paid->total)->toBe(80.0);
});

it('records the discount in the order placed audit log', function (): void {
    $cashier = User::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'role' => 'cashier',
        'is_active' => true,
    ]);

    $orderId = $this->withToken($cashier->createToken('test')->plainTextToken)
        ->postJson('/api/v1/orders', [
            'branch_id' => $this->branch->id,
            'channel' => 'dine_in',
            'discount_type' => 'percentage',
            'discount_value' => 10,
            'discount_reason' => 'خصم موظف',
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 2],
            ],
        ])
        ->assertCreated()
        ->json('data.id');

    $log = Activity::query()
        ->where('description', 'order.placed')
        ->where('subject_id', $orderId)
        ->firstOrFail();

    expect($log->causer_id)->toBe($cashier->id)
        ->and($log->properties['discount_type'])->toBe('percentage')
        ->and((float) $log->properties['discount_value'])->toBe(10.0)
        ->and($log->properties['discount_reason'])->toBe('خصم موظف')
        ->and((float) $log->properties['discount'])->toBe(10.0);
});

it('rejects a discount on order create without payments.discount', function (): void {
    $this->withToken($this->token)
        ->postJson('/api/v1/orders', [
            'branch_id' => $this->branch->id,
            'channel' => 'dine_in',
            'discount_type' => 'fixed',
            'discount_value' => 10,
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 1],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.code', 'ORDER_VALIDATION_FAILED');
});

it('lets a cashier change or clear a discount on an open order', function (): void {
    $cashier = User::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'role' => 'cashier',
        'is_active' => true,
    ]);
    $token = $cashier->createToken('test')->plainTextToken;

    $orderId = $this->withToken($token)
        ->postJson('/api/v1/orders', [
            'branch_id' => $this->branch->id,
            'channel' => 'dine_in',
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 2],
            ],
        ])
        ->assertCreated()
        ->json('data.id');

    $discounted = $this->withToken($token)
        ->patchJson("/api/v1/orders/{$orderId}", [
            'discount_type' => 'fixed',
            'discount_value' => 15,
            'discount_reason' => 'خصم موظف',
        ])
        ->assertOk();

    expect((float) $discounted->json('data.discount'))->toBe(15.0)
        ->and((float) $discounted->json('data.total'))->toBe(85.0);

    $cleared = $this->withToken($token)
        ->patchJson("/api/v1/orders/{$orderId}", [
            'discount_type' => null,
        ])
        ->assertOk()
        ->assertJsonPath('data.discount_type', null);

    expect((float) $cleared->json('data.discount'))->toBe(0.0)
        ->and((float) $cleared->json('data.total'))->toBe(100.0);
});
