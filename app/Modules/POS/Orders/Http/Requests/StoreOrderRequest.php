<?php

declare(strict_types=1);

namespace App\Modules\POS\Orders\Http\Requests;

use App\Modules\POS\Orders\Support\ManualOrderDiscount;
use App\Modules\POS\Orders\Support\OrderLineSelectionRules;
use App\Shared\Support\Http\Requests\ApiFormRequest;

class StoreOrderRequest extends ApiFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'branch_id' => ['required', 'integer'],
            'floor_table_id' => ['nullable', 'integer'],
            'channel' => ['required', 'in:dine_in,qr,whatsapp,talabat,elmenus,own_delivery'],
            'fulfillment_type' => ['nullable', 'in:dine_in,takeaway,delivery'],
            'notes' => ['nullable', 'string'],
            'delivery_address' => ['nullable', 'string', 'max:500'],
            'delivery_fee' => ['nullable', 'numeric', 'min:0'],
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'customer_address_id' => ['nullable', 'integer', 'exists:customer_addresses,id'],
            'district_id' => ['nullable', 'integer', 'exists:districts,id'],
            'coupon_code' => ['nullable', 'string', 'max:50'],
            ...ManualOrderDiscount::rules($this->input('discount_type')),
            'items' => ['required', 'array', 'min:1'],
            'items.*.menu_item_id' => ['required_without:items.*.package_id', 'nullable', 'integer'],
            'items.*.package_id' => ['required_without:items.*.menu_item_id', 'nullable', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.notes' => ['nullable', 'string'],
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
        ];
    }
}
