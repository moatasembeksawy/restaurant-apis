<?php

declare(strict_types=1);

namespace App\Modules\POS\Orders\Services;

use App\Models\User;
use App\Modules\Delivery\Customers\Models\Customer;
use App\Modules\POS\Orders\Models\Order;
use App\Modules\POS\Orders\Support\ManualOrderDiscount;
use App\Modules\POS\Orders\Support\OrderCharges;
use App\Modules\POS\Orders\Support\OrderDeliveryDestination;
use App\Modules\POS\Orders\Support\OrderFulfillment;
use App\Modules\POS\Tables\Models\FloorTable;
use App\Modules\Tenant\Models\Tenant;
use App\Shared\Support\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class OrderUpdateService
{
    /**
     * @param  array{
     *     channel?: string,
     *     fulfillment_type?: string,
     *     floor_table_id?: int|null,
     *     notes?: string|null,
     *     delivery_address?: string|null,
     *     delivery_fee?: float|int|string|null,
     *     customer_id?: int|null,
     *     customer_address_id?: int|null,
     *     district_id?: int|null,
     *     coupon_code?: string|null,
     *     discount_type?: string|null,
     *     discount_value?: float|int|string|null,
     *     discount_reason?: string|null
     * }  $data
     */
    public function update(Order $order, array $data): Order
    {
        if (! $order->canEdit()) {
            throw new InvalidArgumentException(__('Cannot update an order with status: :status', ['status' => $order->status]));
        }

        return DB::transaction(function () use ($order, $data): Order {
            $channel = $data['channel'] ?? $order->channel;
            $floorTableId = array_key_exists('floor_table_id', $data)
                ? ($data['floor_table_id'] !== null ? (int) $data['floor_table_id'] : null)
                : ($order->floor_table_id !== null ? (int) $order->floor_table_id : null);

            $destinationIncoming = array_intersect_key($data, array_flip([
                'customer_id',
                'customer_address_id',
                'district_id',
                'delivery_address',
            ]));

            $destination = OrderDeliveryDestination::resolve(
                incoming: $destinationIncoming,
                current: [
                    'customer_id' => $order->customer_id !== null ? (int) $order->customer_id : null,
                    'customer_address_id' => $order->customer_address_id !== null ? (int) $order->customer_address_id : null,
                    'district_id' => $order->district_id !== null ? (int) $order->district_id : null,
                    'delivery_address' => $order->delivery_address,
                ],
                branchId: (int) $order->branch_id,
            );

            $deliveryAddress = $destination['delivery_address'];
            $customerId = $destination['customer_id'];
            $customerAddressId = $destination['customer_address_id'];
            $districtId = $destination['district_id'];

            $fulfillmentType = $this->resolveFulfillmentType($order, $data, $channel, $floorTableId);

            if (
                in_array($fulfillmentType, [OrderFulfillment::TAKEAWAY, OrderFulfillment::DELIVERY], true)
                && ! array_key_exists('floor_table_id', $data)
            ) {
                $floorTableId = null;
            }

            $feeProvided = array_key_exists('delivery_fee', $data);
            $explicitFee = $feeProvided ? (float) $data['delivery_fee'] : null;

            if ($feeProvided) {
                $deliveryFee = $explicitFee;
            } elseif (array_key_exists('district_id', $data) || array_key_exists('customer_address_id', $data)) {
                $deliveryFee = $destination['suggested_fee'];
            } else {
                $deliveryFee = $fulfillmentType === OrderFulfillment::DELIVERY ? (float) $order->delivery_fee : 0;
            }

            $deliveryFee = OrderFulfillment::normalizeDeliveryFee($fulfillmentType, $deliveryFee);

            OrderFulfillment::validate(
                fulfillmentType: $fulfillmentType,
                channel: $channel,
                floorTableId: $floorTableId,
                deliveryAddress: $deliveryAddress,
            );

            /** @var Tenant $tenant */
            $tenant = app('tenant');

            if (
                $fulfillmentType === OrderFulfillment::DELIVERY
                && $channel === 'qr'
                && ! $tenant->hasFeature('delivery')
            ) {
                throw new InvalidArgumentException('Delivery is not enabled for this restaurant.');
            }

            if ($customerId !== null && Customer::query()->whereKey($customerId)->doesntExist()) {
                throw new InvalidArgumentException('Customer not found.');
            }

            if ($floorTableId !== null) {
                $table = FloorTable::query()
                    ->whereKey($floorTableId)
                    ->where('branch_id', $order->branch_id)
                    ->first();

                if ($table === null) {
                    throw new InvalidArgumentException('Table not found.');
                }
            }

            $previousTableId = $order->floor_table_id !== null ? (int) $order->floor_table_id : null;

            $charges = OrderCharges::resolve($tenant, $order->branch);

            $attributes = [
                'channel' => $channel,
                'fulfillment_type' => $fulfillmentType,
                'floor_table_id' => $floorTableId,
                'customer_id' => $customerId,
                'customer_address_id' => $customerAddressId,
                'district_id' => $districtId,
                'delivery_address' => $deliveryAddress,
                'delivery_fee' => $deliveryFee,
                'tax_rate' => $charges['tax_rate'],
                'tax_rate_applies_to' => $charges['tax_rate_applies_to'],
                'service_charge_rate' => $charges['service_charge_rate'],
                'service_charge_applies_to' => $charges['service_charge_applies_to'],
            ];

            if (array_key_exists('notes', $data)) {
                $attributes['notes'] = $data['notes'];
            }

            if (array_key_exists('coupon_code', $data)) {
                $code = is_string($data['coupon_code']) ? strtoupper(trim($data['coupon_code'])) : null;
                $attributes['coupon_code'] = $code === '' ? null : $code;
            }

            $discountTouched = array_key_exists('discount_type', $data)
                || array_key_exists('discount_value', $data)
                || array_key_exists('discount_reason', $data);

            if ($discountTouched) {
                $user = auth()->user();
                ManualOrderDiscount::assertCanApply($user instanceof User ? $user : null);

                $type = array_key_exists('discount_type', $data)
                    ? (is_string($data['discount_type']) ? $data['discount_type'] : null)
                    : $order->discount_type;
                $keepStoredValue = $type !== null && $type === $order->discount_type;
                $value = array_key_exists('discount_value', $data)
                    ? $data['discount_value']
                    : ($keepStoredValue ? $order->discount_value : null);
                $reason = array_key_exists('discount_reason', $data)
                    ? (is_string($data['discount_reason']) ? $data['discount_reason'] : null)
                    : $order->discount_reason;

                ManualOrderDiscount::assign($order, $type, $value, $reason);
                $attributes['discount_type'] = $order->discount_type;
                $attributes['discount_value'] = $order->discount_value;
                $attributes['discount_reason'] = $order->discount_reason;
            }

            $requiresTracking = OrderFulfillment::requiresDeliveryTracking($fulfillmentType);
            if ($requiresTracking && $order->delivery_status === null) {
                $attributes['delivery_status'] = 'pending';
            }

            if (! $requiresTracking && $order->delivery_status !== null) {
                $attributes['delivery_status'] = null;
                $attributes['rider_id'] = null;
            }

            $order->update($attributes);
            $order->recalculateTotals();

            if (array_key_exists('coupon_code', $data)
                && filled($order->coupon_code)
                && $order->adjustments()->where('source', 'coupon')->doesntExist()
            ) {
                throw new InvalidArgumentException('Coupon code is invalid or not eligible for this order.');
            }

            $this->syncTableOccupancy($previousTableId, $floorTableId);

            AuditLogger::log('order.updated', $order, [
                'channel' => $order->channel,
                'fulfillment_type' => $order->fulfillment_type,
                'floor_table_id' => $order->floor_table_id,
                ...($discountTouched ? ManualOrderDiscount::auditContext($order) : []),
            ]);

            return $order->fresh(['items', 'table', 'waiter', 'customer', 'district', 'customerAddress.district', 'payment.splits', 'adjustments']) ?? $order;
        });
    }

    /**
     * Apply the address and delivery fee sent at payment.
     * District is optional. A sent delivery_fee is kept even when a district is present.
     *
     * @param  array{
     *     delivery_address?: string|null,
     *     delivery_fee?: float|int|string|null,
     *     customer_id?: int|null,
     *     customer_address_id?: int|null,
     *     district_id?: int|null
     * }  $data
     */
    public function applyDeliveryAtPayment(Order $order, array $data): Order
    {
        $deliveryKeys = [
            'delivery_address',
            'delivery_fee',
            'customer_id',
            'customer_address_id',
            'district_id',
        ];

        if (array_intersect_key($data, array_flip($deliveryKeys)) === []) {
            return $order;
        }

        return DB::transaction(function () use ($order, $data): Order {
            $destinationIncoming = array_intersect_key($data, array_flip([
                'customer_id',
                'customer_address_id',
                'district_id',
                'delivery_address',
            ]));

            $destination = OrderDeliveryDestination::resolve(
                incoming: $destinationIncoming,
                current: [
                    'customer_id' => $order->customer_id !== null ? (int) $order->customer_id : null,
                    'customer_address_id' => $order->customer_address_id !== null ? (int) $order->customer_address_id : null,
                    'district_id' => $order->district_id !== null ? (int) $order->district_id : null,
                    'delivery_address' => $order->delivery_address,
                ],
                branchId: (int) $order->branch_id,
            );

            $deliveryAddress = $destination['delivery_address'];
            $customerId = $destination['customer_id'];
            $customerAddressId = $destination['customer_address_id'];
            $districtId = $destination['district_id'];

            $feeProvided = array_key_exists('delivery_fee', $data);
            $fulfillmentType = $order->fulfillment_type;
            $channel = $order->channel;
            $floorTableId = $order->floor_table_id !== null ? (int) $order->floor_table_id : null;

            if (
                $fulfillmentType !== OrderFulfillment::DELIVERY
                && (
                    filled($deliveryAddress)
                    || ($feeProvided && (float) $data['delivery_fee'] > 0)
                    || array_key_exists('customer_address_id', $data)
                )
            ) {
                $fulfillmentType = OrderFulfillment::DELIVERY;
                $floorTableId = null;
            }

            if ($feeProvided) {
                $deliveryFee = (float) $data['delivery_fee'];
            } elseif (array_key_exists('district_id', $data) || array_key_exists('customer_address_id', $data)) {
                $deliveryFee = $destination['suggested_fee'];
            } else {
                $deliveryFee = $fulfillmentType === OrderFulfillment::DELIVERY ? (float) $order->delivery_fee : 0;
            }

            $deliveryFee = OrderFulfillment::normalizeDeliveryFee($fulfillmentType, $deliveryFee);

            OrderFulfillment::validate(
                fulfillmentType: $fulfillmentType,
                channel: $channel,
                floorTableId: $floorTableId,
                deliveryAddress: $deliveryAddress,
            );

            if ($customerId !== null && Customer::query()->whereKey($customerId)->doesntExist()) {
                throw new InvalidArgumentException('Customer not found.');
            }

            $previousTableId = $order->floor_table_id !== null ? (int) $order->floor_table_id : null;

            $attributes = [
                'fulfillment_type' => $fulfillmentType,
                'floor_table_id' => $floorTableId,
                'customer_id' => $customerId,
                'customer_address_id' => $customerAddressId,
                'district_id' => $districtId,
                'delivery_address' => $deliveryAddress,
                'delivery_fee' => $deliveryFee,
            ];

            if (OrderFulfillment::requiresDeliveryTracking($fulfillmentType) && $order->delivery_status === null) {
                $attributes['delivery_status'] = 'pending';
            }

            $order->update($attributes);
            $order->recalculateTotals();
            $this->syncTableOccupancy($previousTableId, $floorTableId);

            return $order->fresh() ?? $order;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveFulfillmentType(Order $order, array $data, string $channel, ?int $floorTableId): string
    {
        if (array_key_exists('fulfillment_type', $data)) {
            return $data['fulfillment_type'];
        }

        if (array_key_exists('channel', $data) && in_array($channel, ['talabat', 'elmenus', 'own_delivery'], true)) {
            return OrderFulfillment::DELIVERY;
        }

        if ($floorTableId !== null && array_key_exists('floor_table_id', $data)) {
            return OrderFulfillment::DINE_IN;
        }

        return $order->fulfillment_type;
    }

    private function syncTableOccupancy(?int $previousTableId, ?int $newTableId): void
    {
        if ($previousTableId === $newTableId) {
            return;
        }

        if ($previousTableId !== null) {
            FloorTable::releaseIfVacant($previousTableId);
        }

        if ($newTableId !== null) {
            FloorTable::find($newTableId)?->update(['status' => 'occupied']);
        }
    }
}
