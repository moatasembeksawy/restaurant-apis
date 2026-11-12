<?php

declare(strict_types=1);

namespace App\Modules\Tenant\Finance\Http\Requests;

use App\Shared\Support\Http\Requests\ApiFormRequest;

class StoreExpenseCategoryRequest extends ApiFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => [
                'required',
                'string',
                'max:100',
                $this->uniqueForTenant('expense_categories', 'name'),
            ],
            'code' => [
                'nullable',
                'string',
                'max:64',
                $this->uniqueForTenant('expense_categories', 'code'),
            ],
            'allocates_to_item_cost' => ['sometimes', 'boolean'],
        ];
    }
}
