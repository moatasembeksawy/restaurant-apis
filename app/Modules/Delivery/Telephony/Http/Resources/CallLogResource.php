<?php

declare(strict_types=1);

namespace App\Modules\Delivery\Telephony\Http\Resources;

use App\Modules\Delivery\Customers\Http\Resources\CustomerResource;
use App\Modules\Delivery\Telephony\Models\CallLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CallLog */
class CallLogResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'branch_id' => $this->branch_id,
            'phone' => $this->phone,
            'source' => $this->source,
            'customer' => $this->customer
                ? (new CustomerResource($this->customer))->resolve($request)
                : null,
            'received_at' => $this->created_at?->toISOString(),
        ];
    }
}
