<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Tenant\Models\Branch;
use App\Modules\Tenant\Models\Tenant;
use Illuminate\Support\Facades\Broadcast;

beforeEach(function (): void {
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'test-key',
        'broadcasting.connections.reverb.secret' => 'test-secret',
        'broadcasting.connections.reverb.app_id' => 'test-app',
        'broadcasting.connections.reverb.options.host' => 'localhost',
    ]);

    // Channels are registered on the driver that was active at boot (null in tests).
    Broadcast::forgetDrivers();
    require base_path('routes/channels.php');

    $this->tenant = Tenant::factory()->create(['plan' => 'pro', 'status' => 'active']);
    $this->branch = Branch::factory()->create(['tenant_id' => $this->tenant->id, 'is_default' => true]);
    $this->waiter = User::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'role' => 'waiter',
        'is_active' => true,
    ]);
    $this->token = $this->waiter->createToken('test')->plainTextToken;
});

it('authorizes a staff member for their own branch channel', function (): void {
    $this->withToken($this->token)
        ->postJson('/api/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => "private-branch.{$this->branch->id}",
        ])
        ->assertOk()
        ->assertJsonStructure(['auth']);
});

it('rejects a branch channel from another tenant', function (): void {
    $otherTenant = Tenant::factory()->create(['plan' => 'pro', 'status' => 'active']);
    $otherBranch = Branch::factory()->create(['tenant_id' => $otherTenant->id]);

    $this->withToken($this->token)
        ->postJson('/api/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => "private-branch.{$otherBranch->id}",
        ])
        ->assertForbidden();
});

it('requires authentication', function (): void {
    $this->postJson('/api/broadcasting/auth', [
        'socket_id' => '1234.5678',
        'channel_name' => "private-branch.{$this->branch->id}",
    ])->assertUnauthorized();
});
