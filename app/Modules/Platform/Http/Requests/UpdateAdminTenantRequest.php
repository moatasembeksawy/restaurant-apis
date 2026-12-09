<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Requests;

use App\Modules\Tenant\Support\SocialLinks;
use App\Shared\Support\Http\Requests\ApiFormRequest;

class UpdateAdminTenantRequest extends ApiFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:1000'],
            ...SocialLinks::rules(),
            'subdomain' => ['sometimes', 'string', 'max:50', 'alpha_dash'],
            'locale' => ['sometimes', 'in:ar,en'],
            'custom_domain' => ['nullable', 'string', 'max:255'],
        ];
    }
}
