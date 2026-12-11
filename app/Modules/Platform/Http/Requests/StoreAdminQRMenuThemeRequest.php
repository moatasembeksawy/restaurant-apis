<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Requests;

use App\Modules\Delivery\QRMenu\Support\CssFileRules;
use App\Shared\Support\Http\Requests\ApiFormRequest;
use Illuminate\Validation\Validator;

class StoreAdminQRMenuThemeRequest extends ApiFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80'],
            'slug' => ['required', 'string', 'max:50', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', 'unique:qr_menu_themes,slug'],
            'description' => ['nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
            ...CssFileRules::rules(required: true),
        ];
    }

    public function withValidator(Validator $validator): void
    {
        CssFileRules::validate($validator);
    }
}
