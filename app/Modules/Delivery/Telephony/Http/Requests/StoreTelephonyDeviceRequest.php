<?php

declare(strict_types=1);

namespace App\Modules\Delivery\Telephony\Http\Requests;

use App\Modules\Delivery\Telephony\Models\TelephonyDevice;
use App\Shared\Support\Http\Requests\ApiFormRequest;
use Illuminate\Validation\Rule;

class StoreTelephonyDeviceRequest extends ApiFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'branch_id' => ['required', 'integer'],
            'name' => ['required', 'string', 'max:100'],
            'source' => ['required', 'string', Rule::in(TelephonyDevice::SOURCES)],
        ];
    }
}
