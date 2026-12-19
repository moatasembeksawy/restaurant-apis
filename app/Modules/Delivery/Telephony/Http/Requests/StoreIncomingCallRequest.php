<?php

declare(strict_types=1);

namespace App\Modules\Delivery\Telephony\Http\Requests;

use App\Shared\Support\Http\Requests\ApiFormRequest;
use App\Shared\Support\Phone\ValidPhone;

class StoreIncomingCallRequest extends ApiFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'max:32', new ValidPhone],
        ];
    }
}
