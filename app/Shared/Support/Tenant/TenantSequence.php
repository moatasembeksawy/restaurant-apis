<?php

declare(strict_types=1);

namespace App\Shared\Support\Tenant;

use App\Modules\Tenant\Models\Tenant;
use App\Shared\Support\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

final class TenantSequence
{
    /**
     * Next document number for one tenant. Callers that are already inside a
     * transaction keep the tenant lock until that transaction commits.
     *
     * @param  class-string<Model>  $modelClass
     */
    public static function next(string $modelClass, int $tenantId): int
    {
        $allocate = function () use ($modelClass, $tenantId): int {
            Tenant::query()->whereKey($tenantId)->lockForUpdate()->first();

            $latest = $modelClass::query()
                ->withoutGlobalScope(TenantScope::class)
                ->where('tenant_id', $tenantId)
                ->lockForUpdate()
                ->max('number');

            return ((int) $latest) + 1;
        };

        if (DB::transactionLevel() > 0) {
            return $allocate();
        }

        return DB::transaction($allocate);
    }
}
