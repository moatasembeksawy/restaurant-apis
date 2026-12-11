<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Requests;

use App\Modules\Delivery\QRMenu\Support\CssFileRules;
use App\Shared\Support\Http\Requests\ApiFormRequest;
use Illuminate\Validation\Validator;

class UploadQRMenuThemeFilesRequest extends ApiFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return CssFileRules::rules(required: true);
    }

    public function withValidator(Validator $validator): void
    {
        CssFileRules::validate($validator);
    }
}
