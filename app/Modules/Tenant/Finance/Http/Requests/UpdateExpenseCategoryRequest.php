<?php

declare(strict_types=1);

namespace App\Modules\Tenant\Finance\Http\Requests;

use App\Modules\Tenant\Finance\Models\ExpenseCategory;
use App\Shared\Support\Http\Requests\ApiFormRequest;

class UpdateExpenseCategoryRequest extends ApiFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $category = $this->route('expenseCategory');
        $categoryId = $category instanceof ExpenseCategory ? $category->getKey() : $category;

        return [
            'name' => ['sometimes', 'string', 'max:100', $this->uniqueForTenant('expense_categories', 'name', $categoryId)],
            'code' => ['nullable', 'string', 'max:64', $this->uniqueForTenant('expense_categories', 'code', $categoryId)],
            'is_active' => ['sometimes', 'boolean'],
            'allocates_to_item_cost' => ['sometimes', 'boolean'],
        ];
    }
}
