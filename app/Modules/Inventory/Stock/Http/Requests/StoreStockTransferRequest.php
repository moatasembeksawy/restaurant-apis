<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Stock\Http\Requests;

use App\Shared\Support\Http\Requests\ApiFormRequest;

class StoreStockTransferRequest extends ApiFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'from_inventory_id' => ['required_without:from_branch_id', 'nullable', 'integer'],
            'to_inventory_id' => ['required_without:to_branch_id', 'nullable', 'integer'],
            'from_branch_id' => ['required_without:from_inventory_id', 'nullable', 'integer'],
            'to_branch_id' => ['required_without:to_inventory_id', 'nullable', 'integer'],
            'ingredient_id' => ['required_without:items', 'integer'],
            'quantity' => ['required_without:items', 'numeric', 'min:0.001'],
            'items' => ['required_without:ingredient_id', 'array', 'min:1'],
            'items.*.ingredient_id' => ['required', 'integer', 'distinct'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001'],
            'notes' => ['nullable', 'string', 'max:255'],
        ];
    }
}
