<?php

declare(strict_types=1);

namespace App\Modules\POS\Orders\Services;

use App\Models\User;
use App\Modules\Delivery\Customers\Models\Customer;
use App\Modules\Delivery\WhatsApp\Jobs\SendWhatsAppNotificationJob;
use App\Modules\POS\Orders\Events\OrderPlaced;
use App\Modules\POS\Orders\Models\Order;
use App\Modules\POS\Orders\Support\ManualOrderDiscount;
use App\Modules\POS\Orders\Support\OrderCharges;
use App\Modules\POS\Orders\Support\OrderDeliveryDestination;
use App\Modules\POS\Orders\Support\OrderFulfillment;
use App\Modules\POS\Tables\Models\FloorTable;
use App\Modules\Tenant\BusinessDays\Services\BusinessDayService;
use App\Modules\Tenant\Models\Branch;
use App\Modules\Tenant\Models\Tenant;
use App\Modules\Tenant\Staff\Services\StaffShiftService;
use App\Modules\Tenant\Subscription\Services\PlanLimitService;
use App\Shared\Support\Audit\AuditLogger;
use App\Shared\Support\Authorization\BranchAccess;
use App\Shared\Support\Broadcasting\SafeBroadcast;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class OrderPlacementService
{
    public function __construct(
        private readonly PlanLimitService $planLimits,
        private readonly OrderLineService $lines,
        private readonly BusinessDayService $businessDays,
        private readonly StaffShiftService $shifts,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    public function place(
        int $branchId,
        string $channel,
        array $items,
        ?int $floorTableId = null,
        ?int $waiterId = null,
        ?int $customerId = null,
        ?string $notes = null,
        ?string $deliveryAddress = null,
        ?string $externalRef = null,
        ?string $fulfillmentType = null,
        ?float $deliveryFee = null,
        bool $deliveryFeeProvided = false,
        ?int $customerAddressId = null,
        ?int $districtId = null,
        ?string $couponCode = null,
        ?string $clientOrderId = null,
        ?string $sourceDeviceId = null,
        ?CarbonInterface $offlineCreatedAt = null,
        ?string $discountType = null,
        ?float $discountValue = null,
        ?string $discountReason = null,
    ): Order {
        $this->planLimits->check('orders');

        $user = auth()->user();
        if ($user instanceof User) {
            BranchAccess::assertCanAccess($user, $branchId);
        }

        if (
            $floorTableId !== null
            && FloorTable::query()
                ->whereKey($floorTableId)
                ->where('branch_id', $branchId)
                ->doesntExist()
        ) {
            throw new InvalidArgumentException('Table does not belong to the selected branch.');
        }

        $destination = OrderDeliveryDestination::resolve(
            incoming: array_filter([
                'customer_id' => $customerId,
                'customer_address_id' => $customerAddressId,
                'district_id' => $districtId,
                'delivery_address' => $deliveryAddress,
            ], fn (mixed $value): bool => $value !== null),
            current: [
                'customer_id' => null,
                'customer_address_id' => null,
                'district_id' => null,
                'delivery_address' => null,
            ],
            branchId: $branchId,
        );

        $customerId = $destination['customer_id'];
        $customerAddressId = $destination['customer_address_id'];
        $districtId = $destination['district_id'];
        $deliveryAddress = $destination['delivery_address'];
        $deliveryFee = OrderDeliveryDestination::fee(
            $deliveryFee,
            $deliveryFeeProvided || $deliveryFee !== null,
            $destination['suggested_fee'],
        );

        $fulfillmentType = OrderFulfillment::resolve(
            channel: $channel,
            floorTableId: $floorTableId,
            deliveryAddress: $deliveryAddress,
            fulfillmentType: $fulfillmentType,
        );

        OrderFulfillment::validate(
            fulfillmentType: $fulfillmentType,
            channel: $channel,
            floorTableId: $floorTableId,
            deliveryAddress: $deliveryAddress,
        );

        $deliveryFee = OrderFulfillment::normalizeDeliveryFee($fulfillmentType, $deliveryFee);

        /** @var Tenant $tenant */
        $tenant = app('tenant');
        $businessDay = $this->businessDays->resolveOrOpen(
            $branchId,
            $user instanceof User ? $user : null,
        );
        $activeShift = $user instanceof User ? $this->shifts->resolveActiveShift($user) : null;
        $staffShiftId = $activeShift && (int) $activeShift->branch_id === $branchId
            ? $activeShift->id
            : null;

        if ($customerId !== null && Customer::query()->whereKey($customerId)->doesntExist()) {
            throw new InvalidArgumentException('Customer not found.');
        }

        if (
            $fulfillmentType === OrderFulfillment::DELIVERY
            && $channel === 'qr'
            && ! $tenant->hasFeature('delivery')
        ) {
            throw new InvalidArgumentException('Delivery is not enabled for this restaurant.');
        }

        $charges = OrderCharges::resolve($tenant, Branch::query()->find($branchId));
        $normalizedCoupon = $couponCode !== null && trim($couponCode) !== ''
            ? strtoupper(trim($couponCode))
            : null;

        $manualDiscount = ManualOrderDiscount::normalize($discountType, $discountValue, $discountReason);

        if ($manualDiscount['type'] !== null) {
            ManualOrderDiscount::assertCanApply($user instanceof User ? $user : null);
        }

        $discountType = $manualDiscount['type'];
        $discountValue = $manualDiscount['value'];
        $discountReason = $manualDiscount['reason'];

        $order = DB::transaction(function () use (
            $branchId,
            $floorTableId,
            $waiterId,
            $customerId,
            $customerAddressId,
            $districtId,
            $channel,
            $fulfillmentType,
            $notes,
            $normalizedCoupon,
            $deliveryAddress,
            $deliveryFee,
            $charges,
            $externalRef,
            $clientOrderId,
            $sourceDeviceId,
            $offlineCreatedAt,
            $items,
            $businessDay,
            $staffShiftId,
            $discountType,
            $discountValue,
            $discountReason,
        ): Order {
            $orderNumber = $this->businessDays->allocateOrderNumber($businessDay);
            $order = Order::create([
                'branch_id' => $branchId,
                'business_day_id' => $businessDay->id,
                'business_day_order_number' => $orderNumber,
                'floor_table_id' => $floorTableId,
                'waiter_id' => $waiterId,
                'staff_shift_id' => $staffShiftId,
                'customer_id' => $customerId,
                'customer_address_id' => $customerAddressId,
                'district_id' => $districtId,
                'channel' => $channel,
                'fulfillment_type' => $fulfillmentType,
                'notes' => $notes,
                'coupon_code' => $normalizedCoupon,
                'discount_type' => $discountType,
                'discount_value' => $discountValue,
                'discount_reason' => $discountReason,
                'delivery_address' => $deliveryAddress,
                'delivery_fee' => $deliveryFee,
                'tax_rate' => $charges['tax_rate'],
                'tax_rate_applies_to' => $charges['tax_rate_applies_to'],
                'service_charge_rate' => $charges['service_charge_rate'],
                'service_charge_applies_to' => $charges['service_charge_applies_to'],
                'delivery_status' => OrderFulfillment::requiresDeliveryTracking($fulfillmentType) ? 'pending' : null,
                'external_ref' => $externalRef,
                'client_order_id' => $clientOrderId,
                'source_device_id' => $sourceDeviceId,
                'offline_created_at' => $offlineCreatedAt,
                'status' => 'pending',
            ]);

            foreach ($items as $itemData) {
                $this->lines->add($order, $itemData);
            }

            $order->recalculateTotals();

            if ($normalizedCoupon && $order->adjustments()->where('source', 'coupon')->doesntExist()) {
                throw new InvalidArgumentException('Coupon code is invalid or not eligible for this order.');
            }

            if ($order->floor_table_id) {
                FloorTable::find($order->floor_table_id)?->update(['status' => 'occupied']);
            }

            $order->update(['status' => 'active']);

            return $order->fresh() ?? $order;
        });

        SafeBroadcast::toOthers(new OrderPlaced($order->load('items')));

        AuditLogger::log('order.placed', $order, [
            'channel' => $order->channel,
            'fulfillment_type' => $order->fulfillment_type,
            'total' => $order->total,
            'items_count' => $order->items->count(),
            ...ManualOrderDiscount::auditContext($order),
        ]);

        if (
            in_array($order->channel, ['whatsapp', 'qr', 'own_delivery'], true)
            && $order->customer_id
            && $tenant->hasFeature('whatsapp_ordering')
            && $tenant->whatsapp_phone_number_id
        ) {
            SendWhatsAppNotificationJob::dispatch($order->load('customer'), 'order_confirmed');
        }

        return $order->load(['items', 'district', 'customerAddress.district']);
    }
}
