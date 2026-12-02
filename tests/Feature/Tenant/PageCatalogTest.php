<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Tenant\Models\Branch;
use App\Modules\Tenant\Models\Tenant;
use App\Modules\Tenant\Navigation\PageCatalog;

beforeEach(function (): void {
    config(['sanctum.stateful' => []]);

    $this->tenant = Tenant::factory()->create([
        'plan' => 'pro',
        'status' => 'active',
        'subdomain' => 'pages-cafe',
    ]);
    $this->branch = Branch::factory()->create(['tenant_id' => $this->tenant->id]);
    app()->instance('tenant', $this->tenant);
});

function staffWithRole(string $role, Tenant $tenant, Branch $branch): User
{
    return User::factory()->create([
        'tenant_id' => $tenant->id,
        'branch_id' => $branch->id,
        'role' => $role,
        'is_active' => true,
    ]);
}

it('gives every page its own page permission in the permission catalog', function (): void {
    $owner = staffWithRole('owner', $this->tenant, $this->branch);

    $catalog = collect($this->withToken($owner->createToken('test')->plainTextToken)
        ->getJson('/api/v1/permissions')
        ->assertOk()
        ->json('data'));

    $pagePermissions = $catalog->where('group', 'pages')->pluck('name')->sort()->values()->all();

    expect($pagePermissions)->toHaveCount(35)
        ->toBe(collect(PageCatalog::permissionNames())->sort()->values()->all());

    $pages = collect($this->withToken($owner->createToken('test')->plainTextToken)
        ->getJson('/api/v1/pages')
        ->assertOk()
        ->json('data'))
        ->flatMap(fn (array $group): array => $group['pages']);

    expect($pages->pluck('permission')->unique())->toHaveCount(35)
        ->and($pages->every(fn (array $page): bool => $page['visible']))->toBeTrue()
        ->and($pages->firstWhere('path', '/cashier-pos'))
        ->toMatchArray(['permission' => 'pages.cashier_pos', 'api_permission' => 'orders.create'])
        ->and($pages->firstWhere('path', '/daily-operations/orders'))
        ->toMatchArray(['permission' => 'pages.daily_orders', 'api_permission' => 'orders.view']);

    expect($catalog->pluck('name'))->toContain('orders.view', 'kitchen.view', 'menu.view', 'reports.view');
});

it('translates every permission and page to arabic and english', function (): void {
    $owner = staffWithRole('owner', $this->tenant, $this->branch);
    $token = $owner->createToken('test')->plainTextToken;

    $catalog = collect($this->withToken($token)
        ->withHeader('Accept-Language', 'ar')
        ->getJson('/api/v1/permissions')
        ->assertOk()
        ->json('data'));

    $untranslated = $catalog->filter(fn (array $permission): bool => $permission['labels']['ar'] === $permission['name']
        || $permission['labels']['en'] === $permission['name']
        || $permission['group_labels']['ar'] === $permission['group']
        || $permission['group_labels']['en'] === $permission['group']);

    expect($untranslated->pluck('name')->all())->toBe([])
        ->and($catalog->firstWhere('name', 'orders.view'))
        ->toMatchArray([
            'label' => 'عرض الطلبات',
            'labels' => ['ar' => 'عرض الطلبات', 'en' => 'View orders'],
            'group_label' => 'الطلبات',
        ]);

    $english = collect($this->withToken($token)
        ->withHeader('Accept-Language', 'en')
        ->getJson('/api/v1/pages')
        ->assertOk()
        ->json('data'));

    expect($english->firstWhere('key', 'pos_orders'))
        ->toMatchArray(['name' => 'POS and orders', 'names' => ['ar' => 'نقاط البيع والطلبات', 'en' => 'POS and orders']])
        ->and(collect($english->firstWhere('key', 'pos_orders')['pages'])->firstWhere('key', 'cashier_pos'))
        ->toMatchArray(['name' => 'Cashier screen', 'names' => ['ar' => 'شاشة الكاشير', 'en' => 'Cashier screen']]);
});

it('returns page permissions with the user permissions on me', function (): void {
    $cashier = staffWithRole('cashier', $this->tenant, $this->branch);

    $permissions = $this->withToken($cashier->createToken('test')->plainTextToken)
        ->getJson('/api/v1/auth/me')
        ->assertOk()
        ->json('data.permissions');

    expect($permissions)
        ->toContain('orders.view', 'pages.cashier_pos', 'pages.cashier_dashboard', 'pages.daily_orders', 'pages.tables')
        ->not->toContain('pages.kitchen', 'pages.ingredients', 'pages.roles');
});

it('shows only the pages the role is granted', function (): void {
    $cook = staffWithRole('cook', $this->tenant, $this->branch);

    $groups = collect($this->withToken($cook->createToken('test')->plainTextToken)
        ->getJson('/api/v1/pages')
        ->assertOk()
        ->json('data'));
    $pages = $groups->flatMap(fn (array $group): array => $group['pages']);

    expect($pages->firstWhere('key', 'kitchen')['visible'])->toBeTrue()
        ->and($pages->firstWhere('key', 'daily_orders')['visible'])->toBeTrue()
        ->and($pages->firstWhere('key', 'cashier_pos')['visible'])->toBeFalse()
        ->and($groups->firstWhere('key', 'inventory')['visible'])->toBeFalse();
});

it('lets an owner hide a page from a role without touching its api permissions', function (): void {
    $owner = staffWithRole('owner', $this->tenant, $this->branch);
    $cashier = staffWithRole('cashier', $this->tenant, $this->branch);
    $ownerToken = $owner->createToken('test')->plainTextToken;

    $role = collect($this->withToken($ownerToken)->getJson('/api/v1/roles')->json('data'))
        ->firstWhere('name', 'cashier');

    $permissions = collect($role['permissions'])
        ->reject(fn (string $name): bool => $name === 'pages.cashier_dashboard')
        ->values()
        ->all();

    $this->withToken($ownerToken)
        ->putJson('/api/v1/roles/'.$role['id'].'/permissions', ['permissions' => $permissions])
        ->assertOk();

    app('auth')->forgetGuards();

    $pages = collect($this->withToken($cashier->createToken('test')->plainTextToken)
        ->getJson('/api/v1/pages')
        ->assertOk()
        ->json('data'))
        ->flatMap(fn (array $group): array => $group['pages']);

    expect($pages->firstWhere('key', 'cashier_dashboard')['visible'])->toBeFalse()
        ->and($pages->firstWhere('key', 'reports')['visible'])->toBeTrue();
});
