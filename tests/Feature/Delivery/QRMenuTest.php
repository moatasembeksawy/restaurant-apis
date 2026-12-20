<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\POS\Menu\Models\MenuCategory;
use App\Modules\POS\Menu\Models\MenuItem;
use App\Modules\POS\Orders\Events\OrderPlaced;
use App\Modules\POS\Orders\Models\Order;
use App\Modules\POS\Tables\Models\FloorTable;
use App\Modules\Tenant\Models\Branch;
use App\Modules\Tenant\Models\Tenant;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    Event::fake([OrderPlaced::class]);

    $this->tenant = Tenant::factory()->create([
        'plan' => 'growth',
        'status' => 'active',
        'description' => 'Nile kitchen.',
    ]);

    $this->branch = Branch::factory()->create([
        'tenant_id' => $this->tenant->id,
        'is_default' => true,
        'description' => 'Downtown branch.',
        'phone' => '0223456789',
        'secondary_phone' => '01001234567',
        'complaints_phone' => '01223334455',
    ]);

    $this->category = MenuCategory::factory()->create([
        'tenant_id' => $this->tenant->id,
        'is_visible' => true,
    ]);

    $this->menuItem = MenuItem::factory()->create([
        'tenant_id' => $this->tenant->id,
        'category_id' => $this->category->id,
        'price' => 75.00,
        'is_available' => true,
    ]);

    $this->table = FloorTable::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'status' => 'free',
    ]);
});

it('includes the category photo on the public menu', function (): void {
    $this->category->update(['photo_url' => 'https://cdn.example/mains.jpg']);

    $this->getJson("/api/v1/qr/{$this->table->qr_token}/menu")
        ->assertOk()
        ->assertJsonPath('data.categories.0.photo_url', 'https://cdn.example/mains.jpg');
});

it('includes restaurant social links on the public menu', function (): void {
    $this->tenant->update([
        'social_links' => [
            'instagram' => 'https://instagram.com/nile.kitchen',
            'whatsapp' => 'https://wa.me/201001234567',
        ],
    ]);

    $this->getJson("/api/v1/qr/{$this->table->qr_token}/menu")
        ->assertOk()
        ->assertJsonPath('data.restaurant.social_links.instagram', 'https://instagram.com/nile.kitchen')
        ->assertJsonPath('data.restaurant.social_links.whatsapp', 'https://wa.me/201001234567')
        ->assertJsonPath('data.restaurant.social_links.facebook', null);
});

it('returns menu for a valid qr token', function (): void {
    $this->getJson("/api/v1/qr/{$this->table->qr_token}/menu")
        ->assertOk()
        ->assertJsonPath('data.source', 'table')
        ->assertJsonPath('data.restaurant.name', $this->tenant->name)
        ->assertJsonPath('data.restaurant.description', 'Nile kitchen.')
        ->assertJsonPath('data.branch.description', 'Downtown branch.')
        ->assertJsonPath('data.branch.phone', '0223456789')
        ->assertJsonPath('data.branch.secondary_phone', '01001234567')
        ->assertJsonPath('data.branch.complaints_phone', '01223334455')
        ->assertJsonPath('data.table.name', $this->table->name)
        ->assertJsonStructure([
            'data' => ['source', 'menu_url', 'restaurant', 'branch', 'table', 'categories'],
        ]);
});

it('returns branch menu from shareable branch qr token', function (): void {
    $this->branch->refresh();

    $this->getJson("/api/v1/qr/{$this->branch->qr_menu_token}/menu")
        ->assertOk()
        ->assertJsonPath('data.source', 'branch')
        ->assertJsonPath('data.table', null)
        ->assertJsonPath('data.branch.id', $this->branch->id)
        ->assertJsonStructure(['data' => ['menu_url', 'categories']]);
});

it('places a pickup order via branch menu without a table', function (): void {
    $this->branch->refresh();

    $response = $this->postJson("/api/v1/qr/{$this->branch->qr_menu_token}/orders", [
        'items' => [
            ['menu_item_id' => $this->menuItem->id, 'quantity' => 1],
        ],
        'customer_phone' => '01098765432',
        'customer_name' => 'Sara',
        'notes' => 'Pickup in 20 minutes',
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.source', 'branch')
        ->assertJsonPath('data.fulfillment_type', 'takeaway');

    $order = Order::query()->where('channel', 'qr')->first();
    expect($order->fulfillment_type)->toBe('takeaway');
    expect($order->floor_table_id)->toBeNull();
    expect($order->branch_id)->toBe($this->branch->id);
    expect($this->table->fresh()->status)->toBe('free');
});

it('shows the same categories on every branch menu', function (): void {
    $otherBranch = Branch::factory()->create(['tenant_id' => $this->tenant->id]);

    $shared = MenuCategory::factory()->create([
        'tenant_id' => $this->tenant->id,
        'name_ar' => 'مشروبات',
        'is_visible' => true,
    ]);

    MenuItem::factory()->create([
        'tenant_id' => $this->tenant->id,
        'category_id' => $shared->id,
        'is_available' => true,
    ]);

    $this->branch->refresh();
    $otherBranch->refresh();

    $first = collect(
        $this->getJson("/api/v1/qr/{$this->branch->qr_menu_token}/menu")->assertOk()->json('data.categories'),
    )->pluck('name_ar');
    $second = collect(
        $this->getJson("/api/v1/qr/{$otherBranch->qr_menu_token}/menu")->assertOk()->json('data.categories'),
    )->pluck('name_ar');

    expect($first->all())->toEqual($second->all());
    expect($first)->toContain($this->category->name_ar);
    expect($first)->toContain('مشروبات');
});

it('exposes qr_menu_url on branch listing for staff', function (): void {
    $owner = User::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'role' => 'owner',
        'is_active' => true,
    ]);

    app()->instance('tenant', $this->tenant);

    $this->actingAs($owner, 'sanctum')
        ->getJson('/api/v1/branches')
        ->assertOk()
        ->assertJsonStructure(['data' => [['qr_menu_token', 'qr_menu_url']]])
        ->assertJsonPath('data.0.qr_menu_token', $this->branch->qr_menu_token);
});

it('places an order via qr menu', function (): void {
    $response = $this->postJson("/api/v1/qr/{$this->table->qr_token}/orders", [
        'items' => [
            ['menu_item_id' => $this->menuItem->id, 'quantity' => 2],
        ],
        'customer_phone' => '01012345678',
        'customer_name' => 'أحمد',
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.fulfillment_type', 'dine_in')
        ->assertJsonPath('data.daily_number', 1);

    expect(Order::query()->where('channel', 'qr')->first()->fulfillment_type)->toBe('dine_in');
    expect($this->table->fresh()->status)->toBe('occupied');
});

it('places a delivery order via branch qr menu', function (): void {
    $this->branch->refresh();

    $this->postJson("/api/v1/qr/{$this->branch->qr_menu_token}/orders", [
        'fulfillment_type' => 'delivery',
        'delivery_address' => '12 Abbas El Akkad, Nasr City',
        'customer_phone' => '01055554444',
        'items' => [
            ['menu_item_id' => $this->menuItem->id, 'quantity' => 1],
        ],
    ])
        ->assertCreated()
        ->assertJsonPath('data.fulfillment_type', 'delivery');

    $order = Order::query()->where('channel', 'qr')->first();
    expect($order->fulfillment_type)->toBe('delivery');
    expect($order->delivery_address)->toBe('12 Abbas El Akkad, Nasr City');
    expect($order->delivery_status)->toBe('pending');
});

it('uses the sent delivery fee on a qr delivery order without a district', function (): void {
    $this->branch->refresh();

    $this->postJson("/api/v1/qr/{$this->branch->qr_menu_token}/orders", [
        'fulfillment_type' => 'delivery',
        'delivery_address' => '12 Abbas El Akkad, Nasr City',
        'delivery_fee' => 20,
        'customer_phone' => '01055554444',
        'items' => [
            ['menu_item_id' => $this->menuItem->id, 'quantity' => 1],
        ],
    ])
        ->assertCreated()
        ->assertJsonPath('data.fulfillment_type', 'delivery');

    $order = Order::query()->where('channel', 'qr')->first();
    expect($order->district_id)->toBeNull();
    expect($order->delivery_address)->toBe('12 Abbas El Akkad, Nasr City');
    expect((float) $order->delivery_fee)->toBe(20.0);
    expect((float) $order->total)->toBe(95.0);
});

it('requires delivery address for qr delivery orders', function (): void {
    $this->branch->refresh();

    $this->postJson("/api/v1/qr/{$this->branch->qr_menu_token}/orders", [
        'fulfillment_type' => 'delivery',
        'customer_phone' => '01055554444',
        'items' => [
            ['menu_item_id' => $this->menuItem->id, 'quantity' => 1],
        ],
    ])
        ->assertUnprocessable();
});

it('returns 404 for invalid qr token', function (): void {
    $this->getJson('/api/v1/qr/invalid-token/menu')
        ->assertNotFound()
        ->assertJsonPath('errors.0.code', 'INVALID_QR_TOKEN');
});

it('blocks qr menu when plan does not include feature', function (): void {
    $this->tenant->update(['plan' => 'starter']);

    $this->getJson("/api/v1/qr/{$this->table->qr_token}/menu")
        ->assertStatus(402)
        ->assertJsonPath('errors.0.code', 'FEATURE_NOT_AVAILABLE');
});
