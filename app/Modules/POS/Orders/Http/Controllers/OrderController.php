<?php

declare(strict_types=1);

namespace App\Modules\POS\Orders\Http\Controllers;

use App\Modules\POS\Orders\Http\Requests\IndexOrderRequest;
use App\Modules\POS\Orders\Http\Requests\StoreOrderRequest;
use App\Modules\POS\Orders\Http\Requests\UpdateOrderRequest;
use App\Modules\POS\Orders\Http\Requests\UpdateOrderStatusRequest;
use App\Modules\POS\Orders\Http\Resources\OrderResource;
use App\Modules\POS\Orders\Models\Order;
use App\Modules\POS\Orders\Services\OrderPlacementService;
use App\Modules\POS\Orders\Services\OrderUpdateService;
use App\Modules\POS\Tables\Models\FloorTable;
use App\Shared\Support\Audit\AuditLogger;
use App\Shared\Support\Authorization\BranchAccess;
use App\Shared\Support\Http\Resources\ApiResponse;
use App\Shared\Support\Phone\PhoneNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use InvalidArgumentException;

/**
 * @group Orders
 */
class OrderController extends Controller
{
    public function __construct(
        private readonly OrderPlacementService $orderPlacement,
        private readonly OrderUpdateService $orderUpdate,
    ) {}

    public function index(IndexOrderRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $orders = Order::query()
            ->when($validated['status'] ?? null, fn ($q, $s) => $q->where('status', $s));

        BranchAccess::constrain($orders, $request->user(), $validated['branch_id'] ?? null);

        $orders = $orders
            ->when($validated['business_day_id'] ?? null, fn ($q, $id) => $q->where('business_day_id', $id))
            ->when($validated['table_id'] ?? null, fn ($q, $id) => $q->where('floor_table_id', $id))
            ->when($validated['channel'] ?? null, fn ($q, $c) => $q->where('channel', $c))
            ->when($validated['fulfillment_type'] ?? null, fn ($q, $type) => $q->where('fulfillment_type', $type))
            ->when($validated['phone'] ?? null, function ($q, string $phone): void {
                $q->whereHas('customer', fn ($customer) => $customer->where(
                    'phone',
                    'like',
                    '%'.PhoneNormalizer::searchFragment($phone).'%',
                ));
            })
            ->when($validated['customer_name'] ?? null, function ($q, string $name): void {
                $q->whereHas('customer', fn ($customer) => $customer->where('name', 'like', '%'.$name.'%'));
            })
            ->when($validated['rider_id'] ?? null, fn ($q, $id) => $q->where('rider_id', $id))
            ->when($request->has('has_rider'), function ($q) use ($request): void {
                $request->boolean('has_rider')
                    ? $q->whereNotNull('rider_id')
                    : $q->whereNull('rider_id');
            })
            ->with(['items', 'table', 'waiter', 'customer', 'rider', 'district', 'payment.splits', 'adjustments'])
            ->orderByDesc('created_at')
            ->paginate((int) ($validated['per_page'] ?? 25));

        return ApiResponse::paginated($orders, OrderResource::class);
    }

    public function store(StoreOrderRequest $request): JsonResponse
    {
        $validated = $request->validated();

        try {
            $order = $this->orderPlacement->place(
                branchId: (int) $validated['branch_id'],
                channel: $validated['channel'],
                items: $validated['items'],
                floorTableId: isset($validated['floor_table_id']) ? (int) $validated['floor_table_id'] : null,
                waiterId: $request->user()->id,
                customerId: isset($validated['customer_id']) ? (int) $validated['customer_id'] : null,
                notes: $validated['notes'] ?? null,
                deliveryAddress: $validated['delivery_address'] ?? null,
                fulfillmentType: $validated['fulfillment_type'] ?? null,
                deliveryFee: isset($validated['delivery_fee']) ? (float) $validated['delivery_fee'] : null,
                deliveryFeeProvided: array_key_exists('delivery_fee', $validated),
                customerAddressId: isset($validated['customer_address_id']) ? (int) $validated['customer_address_id'] : null,
                districtId: isset($validated['district_id']) ? (int) $validated['district_id'] : null,
                couponCode: $validated['coupon_code'] ?? null,
                discountType: $validated['discount_type'] ?? null,
                discountValue: isset($validated['discount_value']) ? (float) $validated['discount_value'] : null,
                discountReason: $validated['discount_reason'] ?? null,
            );
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 'ORDER_VALIDATION_FAILED', 422);
        }

        return ApiResponse::created(new OrderResource($order->load(['items.children', 'payment.splits', 'adjustments'])), 'Order placed.');
    }

    public function show(Order $order): JsonResponse
    {
        return ApiResponse::success(new OrderResource($order->load(['items.children', 'items.menuItem', 'table', 'waiter', 'payment.splits', 'customer', 'rider', 'district', 'customerAddress.district', 'adjustments'])));
    }

    public function update(UpdateOrderRequest $request, Order $order): JsonResponse
    {
        if (! $order->canEdit()) {
            return ApiResponse::error(__('Cannot update an order with status: :status', ['status' => $order->status]), 'ORDER_NOT_EDITABLE', 422);
        }

        try {
            $order = $this->orderUpdate->update($order, $request->validated());
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 'ORDER_VALIDATION_FAILED', 422);
        }

        return ApiResponse::success(new OrderResource($order), 'Order updated.');
    }

    public function updateStatus(UpdateOrderStatusRequest $request, Order $order): JsonResponse
    {
        $validated = $request->validated();

        if (! $order->canTransitionTo($validated['status'])) {
            return ApiResponse::error(
                __('Cannot transition order from \':from\' to \':to\'.', [
                    'from' => $order->status,
                    'to' => $validated['status'],
                ]),
                'INVALID_STATUS_TRANSITION',
                422,
            );
        }

        $order->update(['status' => $validated['status']]);

        if (in_array($validated['status'], ['completed', 'cancelled'], true)) {
            FloorTable::releaseIfVacant(
                $order->floor_table_id !== null ? (int) $order->floor_table_id : null,
            );
        }

        if ($validated['status'] === 'cancelled') {
            AuditLogger::log('order.cancelled', $order);
        }

        return ApiResponse::success(new OrderResource($order->load(['payment.splits'])), 'Order status updated.');
    }
}
