<?php

declare(strict_types=1);

namespace App\Shared\Support\Tenant;

use App\Models\User;
use App\Modules\Tenant\Models\Tenant;
use App\Modules\Tenant\Services\TenantOnboardingService;
use Illuminate\Http\Request;

class TenantResolver
{
    public function resolve(Request $request): ?Tenant
    {
        $hostTenant = $this->resolveFromHost($request);
        $user = $request->user();

        if ($user instanceof User) {
            if ($this->hostSpecifiesTenant($request) && (! $hostTenant || $hostTenant->id !== $user->tenant_id)) {
                return null;
            }

            return $user->tenant;
        }

        return $hostTenant;
    }

    public function resolveFromHost(Request $request): ?Tenant
    {
        $host = strtolower($request->getHost());

        $tenant = Tenant::query()
            ->where('custom_domain', $host)
            ->whereNotNull('custom_domain_verified_at')
            ->first();

        if ($tenant) {
            return $tenant;
        }

        $subdomain = $this->subdomainFromHost($host);

        if ($subdomain !== null) {
            return Tenant::query()
                ->where('subdomain', $subdomain)
                ->first();
        }

        $header = (string) config('tenant.subdomain_header', 'X-Tenant-Subdomain');

        if ($subdomain = $request->header($header)) {
            return Tenant::query()
                ->where('subdomain', strtolower((string) $subdomain))
                ->first();
        }

        $parts = explode('.', $host);

        if (count($parts) >= 2 && ! $this->isPlatformHost($host)) {
            return Tenant::query()
                ->where('subdomain', $parts[0])
                ->first();
        }

        return null;
    }

    public function hostSpecifiesTenant(Request $request): bool
    {
        $host = strtolower($request->getHost());

        if (Tenant::query()->where('custom_domain', $host)->whereNotNull('custom_domain_verified_at')->exists()) {
            return true;
        }

        if ($this->isPlatformHost($host)) {
            return false;
        }

        return $this->subdomainFromHost($host) !== null;
    }

    private function subdomainFromHost(string $host): ?string
    {
        $baseDomain = strtolower((string) config('tenant.base_domain', ''));

        if ($baseDomain === '' || ! str_ends_with($host, '.'.$baseDomain)) {
            return null;
        }

        $subdomain = $this->rawSubdomainFromHost($host);

        if ($subdomain === null || TenantOnboardingService::isReservedSubdomain($subdomain)) {
            return null;
        }

        return $subdomain;
    }

    private function rawSubdomainFromHost(string $host): ?string
    {
        $baseDomain = strtolower((string) config('tenant.base_domain', ''));

        if ($baseDomain === '' || ! str_ends_with($host, '.'.$baseDomain)) {
            return null;
        }

        $subdomain = substr($host, 0, -strlen('.'.$baseDomain));

        if ($subdomain === '' || str_contains($subdomain, '.')) {
            return null;
        }

        return $subdomain;
    }

    private function isPlatformHost(string $host): bool
    {
        $baseDomain = strtolower((string) config('tenant.base_domain', ''));

        if ($baseDomain === '') {
            return false;
        }

        if ($host === $baseDomain || $host === 'www.'.$baseDomain) {
            return true;
        }

        $subdomain = $this->rawSubdomainFromHost($host);

        return $subdomain !== null && TenantOnboardingService::isReservedSubdomain($subdomain);
    }
}
