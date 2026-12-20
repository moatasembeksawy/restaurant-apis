<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Delivery\Customers\Models\Customer;
use App\Modules\Delivery\Telephony\Events\IncomingCall;
use App\Modules\Delivery\Telephony\Models\CallLog;
use App\Modules\Delivery\Telephony\Models\TelephonyDevice;
use App\Modules\Tenant\Models\Branch;
use App\Modules\Tenant\Models\Tenant;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create(['plan' => 'growth', 'status' => 'active']);
    $this->branch = Branch::factory()->create(['tenant_id' => $this->tenant->id]);

    $this->manager = User::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'role' => 'manager',
        'is_active' => true,
    ]);

    app()->instance('tenant', $this->tenant);
    $this->token = $this->manager->createToken('test')->plainTextToken;
});

function registerTelephonyDevice(Tenant $tenant, Branch $branch, string $source = 'android'): string
{
    $token = TelephonyDevice::newToken();

    TelephonyDevice::create([
        'tenant_id' => $tenant->id,
        'branch_id' => $branch->id,
        'name' => 'Front desk',
        'source' => $source,
        'token_hash' => TelephonyDevice::hashToken($token),
    ]);

    return $token;
}

it('registers a caller-ID device and returns its token once', function (): void {
    $response = $this->withToken($this->token)
        ->postJson('/api/v1/telephony/devices', [
            'branch_id' => $this->branch->id,
            'name' => 'Cashier Android',
            'source' => 'android',
        ])
        ->assertCreated()
        ->assertJsonPath('data.branch_id', $this->branch->id)
        ->assertJsonMissingPath('data.token_hash');

    $token = $response->json('data.token');

    expect($token)->toBeString()
        ->and(TelephonyDevice::query()->sole()->token_hash)->toBe(TelephonyDevice::hashToken($token));

    $this->withToken($this->token)
        ->getJson('/api/v1/telephony/devices')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonMissingPath('data.0.token');
});

it('forbids cashiers from managing caller-ID devices', function (): void {
    $cashier = User::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'role' => 'cashier',
        'is_active' => true,
    ]);

    $this->withToken($cashier->createToken('test')->plainTextToken)
        ->postJson('/api/v1/telephony/devices', [
            'branch_id' => $this->branch->id,
            'name' => 'Cashier Android',
            'source' => 'android',
        ])
        ->assertForbidden();
});

it('broadcasts an incoming call with the matching customer to the device branch', function (): void {
    Event::fake([IncomingCall::class]);

    $customer = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
        'phone' => '01098765432',
        'name' => 'أحمد',
    ]);
    $deviceToken = registerTelephonyDevice($this->tenant, $this->branch);
    app()->forgetInstance('tenant');

    $this->withToken($deviceToken)
        ->postJson('/api/v1/telephony/incoming-call', ['phone' => '+20 109 876 5432'])
        ->assertCreated()
        ->assertJsonPath('data.phone', '+201098765432')
        ->assertJsonPath('data.branch_id', $this->branch->id)
        ->assertJsonPath('data.source', 'android')
        ->assertJsonPath('data.customer.id', $customer->id)
        ->assertJsonPath('data.customer.name', 'أحمد');

    Event::assertDispatched(IncomingCall::class, function (IncomingCall $event) use ($customer): bool {
        return $event->broadcastOn()->name === "private-branch.{$this->branch->id}"
            && $event->broadcastAs() === 'call.incoming'
            && $event->broadcastWith()['phone'] === '+201098765432'
            && $event->broadcastWith()['customer']['id'] === $customer->id;
    });

    expect(CallLog::query()->forTenant($this->tenant->id)->sole()->customer_id)->toBe($customer->id)
        ->and(TelephonyDevice::query()->forTenant($this->tenant->id)->sole()->last_seen_at)->not->toBeNull();
});

it('broadcasts unknown callers without a customer', function (): void {
    Event::fake([IncomingCall::class]);

    $deviceToken = registerTelephonyDevice($this->tenant, $this->branch, 'landline');

    $this->withHeader('X-Telephony-Token', $deviceToken)
        ->postJson('/api/v1/telephony/incoming-call', ['phone' => '0223456789'])
        ->assertCreated()
        ->assertJsonPath('data.phone', '+20223456789')
        ->assertJsonPath('data.customer', null);

    Event::assertDispatched(IncomingCall::class);
});

it('does not match a customer from another tenant', function (): void {
    Event::fake([IncomingCall::class]);

    Customer::factory()->create(['phone' => '01098765432']);
    $deviceToken = registerTelephonyDevice($this->tenant, $this->branch);

    $this->withToken($deviceToken)
        ->postJson('/api/v1/telephony/incoming-call', ['phone' => '01098765432'])
        ->assertCreated()
        ->assertJsonPath('data.customer', null);
});

it('rejects incoming calls with an invalid device token', function (): void {
    $this->withToken('not-a-real-token')
        ->postJson('/api/v1/telephony/incoming-call', ['phone' => '01098765432'])
        ->assertUnauthorized()
        ->assertJsonPath('errors.0.code', 'TELEPHONY_UNAUTHENTICATED');

    expect(CallLog::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('rejects staff tokens on the device endpoint', function (): void {
    $this->withToken($this->token)
        ->postJson('/api/v1/telephony/incoming-call', ['phone' => '01098765432'])
        ->assertUnauthorized();
});

it('rejects an unusable caller number and logs it', function (): void {
    Log::spy();
    $deviceToken = registerTelephonyDevice($this->tenant, $this->branch);

    $this->withToken($deviceToken)
        ->postJson('/api/v1/telephony/incoming-call', ['phone' => 'Private'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.field', 'phone');

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Telephony: incoming call rejected'
            && $context['branch_id'] === $this->branch->id
            && $context['phone'] === '"Private"')
        ->once();
});

it('accepts caller numbers reported in Arabic digits', function (): void {
    Event::fake([IncomingCall::class]);
    $deviceToken = registerTelephonyDevice($this->tenant, $this->branch);

    $this->withToken($deviceToken)
        ->postJson('/api/v1/telephony/incoming-call', ['phone' => '٠١٠٩٨٧٦٥٤٣٢'])
        ->assertCreated()
        ->assertJsonPath('data.phone', '+201098765432');
});

it('still logs the call when the WebSocket server is unreachable', function (): void {
    Event::listen(IncomingCall::class, fn () => throw new RuntimeException('Reverb is down'));

    $deviceToken = registerTelephonyDevice($this->tenant, $this->branch);

    $this->withToken($deviceToken)
        ->postJson('/api/v1/telephony/incoming-call', ['phone' => '01098765432'])
        ->assertCreated();

    expect(CallLog::query()->forTenant($this->tenant->id)->count())->toBe(1);
});

it('returns only calls newer than after_id for polling', function (): void {
    $seen = CallLog::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'phone' => '+201000000001', 'source' => 'android']);
    CallLog::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'phone' => '+201000000002', 'source' => 'android']);

    $this->withToken($this->token)
        ->getJson("/api/v1/telephony/calls?after_id={$seen->id}")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.phone', '+201000000002');
});

it('lists recent calls for the branch, newest first', function (): void {
    $otherBranch = Branch::factory()->create(['tenant_id' => $this->tenant->id]);
    $cashier = User::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'role' => 'cashier',
        'is_active' => true,
    ]);

    CallLog::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'phone' => '+201000000001', 'source' => 'android']);
    CallLog::create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'phone' => '+201000000002', 'source' => 'android']);
    CallLog::create(['tenant_id' => $this->tenant->id, 'branch_id' => $otherBranch->id, 'phone' => '+201000000003', 'source' => 'voip']);

    $this->withToken($cashier->createToken('test')->plainTextToken)
        ->getJson('/api/v1/telephony/calls')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.phone', '+201000000002');
});
