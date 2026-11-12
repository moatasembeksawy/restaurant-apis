<?php

declare(strict_types=1);

namespace App\Modules\Delivery\Customers\Http\Requests;

use App\Shared\Support\Http\Requests\ApiFormRequest;
use Illuminate\Validation\Rule;

class UpdateCustomerAddressRequest extends ApiFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $districtExists = Rule::exists('districts', 'id')
            ->where('is_active', true)
            ->where('tenant_id', $this->resolvedTenantId());

        return [
            'district_id' => ['sometimes', 'integer', $districtExists],
            'label' => ['nullable', 'string', 'max:50'],
            'address' => ['sometimes', 'string', 'max:500'],
            'is_default' => ['sometimes', 'boolean'],
        ];
    }
}
