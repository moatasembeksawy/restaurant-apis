<?php

declare(strict_types=1);

namespace App\Modules\Delivery\Telephony\Http\Requests;

use App\Shared\Support\Http\Requests\ApiFormRequest;

class IndexCallLogRequest extends ApiFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'branch_id' => ['nullable', 'integer'],
            'phone' => ['nullable', 'string', 'max:32'],
            'after_id' => ['nullable', 'integer', 'min:0'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
