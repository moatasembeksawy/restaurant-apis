<?php

declare(strict_types=1);

namespace App\Modules\POS\Menu\Http\Requests;

use App\Shared\Support\Http\Requests\ApiFormRequest;

class UpdateBranchItemMenuRequest extends ApiFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'is_available' => ['required', 'boolean'],
            'price' => ['nullable', 'numeric', 'min:0'],
        ];
    }
}
