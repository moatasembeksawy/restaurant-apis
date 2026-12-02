<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Stock\Http\Requests;

use App\Shared\Support\Http\Requests\ApiFormRequest;

class IndexInventoryRequest extends ApiFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'active' => ['nullable', 'boolean'],
            'standalone' => ['nullable', 'boolean'],
        ];
    }
}
