<?php

declare(strict_types=1);

namespace App\Modules\Delivery\Telephony\Http\Requests;

use App\Modules\Delivery\Telephony\Models\TelephonyDevice;
use App\Shared\Support\Http\Requests\ApiFormRequest;
use App\Shared\Support\Phone\ValidPhone;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Support\Facades\Log;

class StoreIncomingCallRequest extends ApiFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'max:32', new ValidPhone],
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        $device = $this->attributes->get('telephony_device');

        Log::warning('Telephony: incoming call rejected', [
            'device_id' => $device instanceof TelephonyDevice ? $device->id : null,
            'branch_id' => $device instanceof TelephonyDevice ? $device->branch_id : null,
            'phone' => mb_substr((string) json_encode($this->input('phone'), JSON_UNESCAPED_UNICODE), 0, 64),
            'errors' => $validator->errors()->all(),
        ]);

        parent::failedValidation($validator);
    }
}
