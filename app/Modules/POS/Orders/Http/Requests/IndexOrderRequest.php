<?php

declare(strict_types=1);

namespace App\Modules\POS\Orders\Http\Requests;

use App\Shared\Support\Http\Requests\ApiFormRequest;
use App\Shared\Support\Http\Requests\Concerns\HasPaginationRules;

class IndexOrderRequest extends ApiFormRequest
{
    use HasPaginationRules;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return array_merge([
            'status' => ['nullable', 'in:active,cooking,ready,completed,paid,cancelled'],
            'branch_id' => ['nullable', 'integer'],
            'business_day_id' => ['nullable', 'integer', 'exists:business_days,id'],
            'table_id' => ['nullable', 'integer'],
            'channel' => ['nullable', 'in:dine_in,qr,whatsapp,talabat,elmenus,own_delivery'],
            'fulfillment_type' => ['nullable', 'in:dine_in,takeaway,delivery'],
            'phone' => ['nullable', 'string', 'max:20'],
            'customer_name' => ['nullable', 'string', 'max:100'],
            'rider_id' => ['nullable', 'integer'],
            'has_rider' => ['nullable', 'boolean'],
        ], $this->paginationRules());
    }
}
