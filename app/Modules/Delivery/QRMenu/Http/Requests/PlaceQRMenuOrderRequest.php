<?php

declare(strict_types=1);

namespace App\Modules\Delivery\QRMenu\Http\Requests;

use App\Modules\POS\Orders\Support\OrderLineSelectionRules;
use App\Shared\Support\Http\Requests\ApiFormRequest;
use App\Shared\Support\Phone\ValidPhone;

class PlaceQRMenuOrderRequest extends ApiFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'coupon_code' => ['nullable', 'string', 'max:50'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.menu_item_id' => ['required_without:items.*.package_id', 'nullable', 'integer'],
            'items.*.package_id' => ['required_without:items.*.menu_item_id', 'nullable', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
            'items.*.menu_item_ids' => ['nullable', 'array'],
            'items.*.menu_item_ids.*' => ['integer'],
            'items.*.slots' => ['nullable', 'array'],
            'items.*.selections' => ['nullable', 'array'],
            'items.*.selections.*.slot_id' => ['nullable', 'integer'],
            'items.*.selections.*.id' => ['nullable', 'integer'],
            'items.*.selections.*.menu_item_id' => ['nullable', 'integer'],
            'items.*.selections.*.menu_item_ids' => ['nullable', 'array'],
            'items.*.selections.*.menu_item_ids.*' => ['integer'],
            'items.*.package_selections' => ['nullable', 'array'],
            'items.*.package_selections.*.slot_id' => ['nullable', 'integer'],
            'items.*.package_selections.*.id' => ['nullable', 'integer'],
            'items.*.package_selections.*.menu_item_id' => ['nullable', 'integer'],
            'items.*.package_selections.*.menu_item_ids' => ['nullable', 'array'],
            'items.*.package_selections.*.menu_item_ids.*' => ['integer'],
            'items.*.package_selections.*.quantity' => ['nullable', 'integer', 'min:1'],
            'items.*.slots.*.slot_id' => ['nullable', 'integer'],
            'items.*.slots.*.id' => ['nullable', 'integer'],
            'items.*.slots.*.menu_item_id' => ['nullable', 'integer'],
            'items.*.slots.*.menu_item_ids' => ['nullable', 'array'],
            'items.*.slots.*.menu_item_ids.*' => ['integer'],
            ...OrderLineSelectionRules::fields('items.*.selections.*.'),
            ...OrderLineSelectionRules::sizes('items.*.'),
            'customer_name' => ['nullable', 'string', 'max:100'],
            'customer_phone' => ['nullable', 'string', 'max:20', new ValidPhone],
            'notes' => ['nullable', 'string', 'max:500'],
            'table_label' => ['nullable', 'string', 'max:50'],
            'fulfillment_type' => ['nullable', 'in:takeaway,delivery'],
            'delivery_address' => ['required_if:fulfillment_type,delivery', 'nullable', 'string', 'max:500'],
            'delivery_fee' => ['nullable', 'numeric', 'min:0'],
            'district_id' => ['nullable', 'integer', 'exists:districts,id'],
        ];
    }
}
