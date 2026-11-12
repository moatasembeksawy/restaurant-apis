<?php

declare(strict_types=1);

namespace App\Modules\Tenant\Districts\Http\Requests;

use App\Shared\Support\Http\Requests\ApiFormRequest;
use Illuminate\Validation\Rule;

class IndexDistrictRequest extends ApiFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $branchExists = Rule::exists('branches', 'id')->where('tenant_id', $this->resolvedTenantId());

        return [
            'branch_id' => ['nullable', 'integer', $branchExists],
            'is_active' => ['nullable', 'boolean'],
        ];
    }
}
