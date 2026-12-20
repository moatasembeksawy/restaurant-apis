<?php

declare(strict_types=1);

namespace App\Shared\Support\Http\Middleware;

use App\Modules\Delivery\Telephony\Models\TelephonyDevice;
use App\Modules\Tenant\Models\Tenant;
use App\Modules\Tenant\Subscription\Services\SubscriptionService;
use App\Shared\Support\Http\Resources\ApiResponse;
use App\Shared\Support\Scopes\TenantScope;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates caller-ID devices (Android forwarder, landline box, VoIP webhook)
 * by their per-branch token and resolves the tenant from the device.
 */
class AuthenticateTelephonyDevice
{
    public function __construct(private readonly SubscriptionService $subscriptions) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken() ?? (string) $request->header('X-Telephony-Token', '');

        $device = $token === '' ? null : TelephonyDevice::query()
            ->withoutGlobalScope(TenantScope::class)
            ->where('token_hash', TelephonyDevice::hashToken($token))
            ->first();

        $tenant = $device ? Tenant::query()->find($device->tenant_id) : null;

        if (! $device || ! $tenant) {
            Log::warning('Telephony: invalid device token', ['ip' => $request->ip(), 'has_token' => $token !== '']);

            return ApiResponse::error('Invalid telephony device token.', 'TELEPHONY_UNAUTHENTICATED', 401);
        }

        $tenant = $this->subscriptions->resolveBillingState($tenant);

        if ($tenant->status === 'suspended') {
            return ApiResponse::error('Account suspended. Please renew your subscription.', 'ACCOUNT_SUSPENDED', 403);
        }

        app()->instance('tenant', $tenant);
        app(PermissionRegistrar::class)->setPermissionsTeamId($tenant->id);

        $request->attributes->set('telephony_device', $device);

        return $next($request);
    }
}
