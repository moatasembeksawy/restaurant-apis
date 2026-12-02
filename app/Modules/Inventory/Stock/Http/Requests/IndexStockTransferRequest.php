<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Stock\Http\Requests;

use App\Shared\Support\Http\Requests\ApiFormRequest;

class IndexStockTransferRequest extends ApiFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'branch_id' => ['nullable', 'integer'],
            'inventory_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'in:pending,preparing,in_transit,completed,cancelled'],
        ];
    }
}
