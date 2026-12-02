<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Stock\Http\Requests;

use App\Shared\Support\Http\Requests\ApiFormRequest;

class StoreStockCountRequest extends ApiFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'inventory_id' => ['required_without:branch_id', 'nullable', 'integer'],
            'branch_id' => ['required_without:inventory_id', 'nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:255'],
        ];
    }
}
