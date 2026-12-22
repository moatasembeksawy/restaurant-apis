<?php

declare(strict_types=1);

namespace App\Shared\Support\Http\Middleware;

use App\Modules\Tenant\Subscription\Services\SubscriptionService;
use App\Shared\Support\Tenant\TenantResolver;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;

class TenantMiddleware
{
    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly TenantResolver $tenantResolver,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $tenant = $this->tenantResolver->resolve($request);

        if (! $tenant) {
            $user = $request->user();
            $hostTenant = $this->tenantResolver->resolveFromHost($request);

            if ($user && $this->tenantResolver->hostSpecifiesTenant($request) && $hostTenant && $hostTenant->id !== $user->tenant_id) {
                return response()->json([
                    'errors' => [[
                        'message' => __('This account does not belong to this restaurant.'),
                        'code' => 'TENANT_MISMATCH',
                    ]],
                ], Response::HTTP_FORBIDDEN);
            }

            return response()->json([
                'errors' => [['message' => __('Tenant not found.'), 'code' => 'TENANT_NOT_FOUND']],
            ], Response::HTTP_NOT_FOUND);
        }

        if (! ResolveLocale::hasRequestedLocale($request)) {
            App::setLocale($tenant->locale);
        }

        $tenant = $this->subscriptions->resolveBillingState($tenant);

        if ($tenant->status === 'suspended' && ! $this->allowsSuspendedAccess($request)) {
            return response()->json([
                'errors' => [[
                    'message' => __('Account suspended. Please renew your subscription.'),
                    'code' => 'ACCOUNT_SUSPENDED',
                    'upgrade_url' => url('/api/v1/subscription/upgrade'),
                ]],
            ], Response::HTTP_FORBIDDEN);
        }

        if ($tenant->status === 'grace_period') {
            $request->headers->set('X-Account-Warning', 'grace_period');
            $request->headers->set(
                'X-Grace-Period-Ends-At',
                $tenant->grace_period_ends_at?->toISOString() ?? '',
            );
        }

        app()->instance('tenant', $tenant);
        app(PermissionRegistrar::class)->setPermissionsTeamId($tenant->id);

        return $next($request);
    }

    private function allowsSuspendedAccess(Request $request): bool
    {
        return $request->is('api/v1/subscription', 'api/v1/subscription/*');
    }
}
