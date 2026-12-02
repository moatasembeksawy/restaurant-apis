<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Stock\Http\Requests;

use App\Shared\Support\Http\Requests\ApiFormRequest;

class UpdateInventoryRequest extends ApiFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:100'],
            'name_ar' => ['nullable', 'string', 'max:100'],
            'code' => ['nullable', 'string', 'max:32'],
            'branch_id' => ['nullable', 'integer'],
            'allow_negative_stock' => ['sometimes', 'boolean'],
        ];
    }
}
