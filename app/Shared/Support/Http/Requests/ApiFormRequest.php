<?php

declare(strict_types=1);

namespace App\Shared\Support\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;

abstract class ApiFormRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function uniqueForTenant(string $table, string $column, mixed $ignore = null): Unique
    {
        $tenantId = $this->resolvedTenantId();

        $rule = Rule::unique($table, $column)->where(
            fn ($query) => $query->where($table.'.tenant_id', $tenantId),
        );

        if ($ignore !== null && $ignore !== '') {
            $rule->ignore($ignore);
        }

        return $rule;
    }

    protected function resolvedTenantId(): int
    {
        if (app()->bound('tenant') && app('tenant')?->id !== null) {
            return (int) app('tenant')->id;
        }

        return (int) ($this->user()?->tenant_id ?? 0);
    }
}
