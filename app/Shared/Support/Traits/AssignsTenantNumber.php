<?php

declare(strict_types=1);

namespace App\Shared\Support\Traits;

use App\Shared\Support\Tenant\TenantSequence;

trait AssignsTenantNumber
{
    protected static function bootAssignsTenantNumber(): void
    {
        static::creating(function (self $model): void {
            if (! empty($model->number)) {
                return;
            }

            $tenantId = (int) ($model->tenant_id ?: (app()->bound('tenant') ? app('tenant')?->id : 0));

            if ($tenantId < 1) {
                return;
            }

            $model->number = TenantSequence::next($model::class, $tenantId);
        });
    }
}
