<?php

declare(strict_types=1);

namespace App\Shared\Support\Http\Requests;

use App\Models\User;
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

        $user = $this->user();

        if ($user instanceof User && $user->tenant_id !== null) {
            return (int) $user->tenant_id;
        }

        return 0;
    }
}
