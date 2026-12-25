<?php

declare(strict_types=1);

namespace App\Modules\POS\Orders\Support;

use App\Models\User;
use App\Modules\POS\Offers\Models\OrderAdjustment;
use App\Modules\POS\Orders\Models\Order;
use InvalidArgumentException;

final class ManualOrderDiscount
{
    public const PERMISSION = 'payments.discount';

    public const TYPE_PERCENTAGE = 'percentage';

    public const TYPE_FIXED = 'fixed';

    /**
     * Request rules for discount_type, discount_value, and discount_reason.
     * discount_reason is always optional.
     *
     * @return array<string, list<string>>
     */
    public static function rules(mixed $type, string $prefix = ''): array
    {
        $valueRules = ['nullable', 'numeric', 'min:0', "required_with:{$prefix}discount_type"];

        if ($type === self::TYPE_PERCENTAGE) {
            $valueRules[] = 'max:100';
        }

        return [
            "{$prefix}discount_type" => ['nullable', 'in:'.self::TYPE_PERCENTAGE.','.self::TYPE_FIXED],
            "{$prefix}discount_value" => $valueRules,
            "{$prefix}discount_reason" => ['nullable', 'string', 'max:255'],
        ];
    }

    public static function assertCanApply(?User $user): void
    {
        if (! $user instanceof User || ! $user->checkPermissionTo(self::PERMISSION, 'web')) {
            throw new InvalidArgumentException('You do not have permission to apply a discount.');
        }
    }

    /**
     * @return array{type: ?string, value: ?float, reason: ?string}
     */
    public static function normalize(?string $type, mixed $value, ?string $reason): array
    {
        $type = $type !== null && trim($type) !== '' ? trim($type) : null;
        $value = $value === null || $value === '' ? null : (float) $value;

        if ($type === null) {
            if ($value !== null && $value > 0) {
                throw new InvalidArgumentException('A discount type is required when a discount value is set.');
            }

            return ['type' => null, 'value' => null, 'reason' => null];
        }

        if (! in_array($type, [self::TYPE_PERCENTAGE, self::TYPE_FIXED], true)) {
            throw new InvalidArgumentException('Discount type must be percentage or fixed.');
        }

        if ($value === null) {
            throw new InvalidArgumentException('A discount value is required when a discount type is set.');
        }

        if ($value < 0) {
            throw new InvalidArgumentException('Discount value cannot be negative.');
        }

        if ($type === self::TYPE_PERCENTAGE && $value > 100) {
            throw new InvalidArgumentException('A percentage discount cannot exceed 100.');
        }

        return [
            'type' => $type,
            'value' => round($value, 2),
            'reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
        ];
    }

    public static function assign(Order $order, ?string $type, mixed $value, ?string $reason): void
    {
        $discount = self::normalize($type, $value, $reason);

        $order->discount_type = $discount['type'];
        $order->discount_value = $discount['value'];
        $order->discount_reason = $discount['reason'];

        if ($discount['type'] === null) {
            $order->adjustments()->where('source', OrderAdjustment::SOURCE_MANUAL)->delete();
        }
    }

    /**
     * Recompute the cashier discount from the stored type and value.
     * Percentage discounts follow the current product subtotal.
     * Legacy payment discounts without stored fields are left in place.
     */
    public static function sync(Order $order): void
    {
        if (! $order->discount_type || $order->discount_value === null) {
            return;
        }

        $order->adjustments()->where('source', OrderAdjustment::SOURCE_MANUAL)->delete();

        $subtotal = (float) $order->subtotal;
        $existing = (float) $order->adjustments()
            ->where('source', '!=', OrderAdjustment::SOURCE_MANUAL)
            ->sum('amount');
        $computed = $order->discount_type === self::TYPE_PERCENTAGE
            ? round($subtotal * ((float) $order->discount_value / 100), 2)
            : round((float) $order->discount_value, 2);
        $remaining = max(0.0, round($subtotal - $existing, 2));
        $discount = min(max(0.0, $computed), $remaining);

        if ($discount <= 0) {
            return;
        }

        $order->adjustments()->create([
            'source' => OrderAdjustment::SOURCE_MANUAL,
            'offer_id' => null,
            'amount' => $discount,
            'label' => $order->discount_reason ?: 'Manual discount',
        ]);
    }

    /**
     * @return array{discount_type: ?string, discount_value: ?float, discount_reason: ?string, discount: float}
     */
    public static function auditContext(Order $order): array
    {
        return [
            'discount_type' => $order->discount_type,
            'discount_value' => $order->discount_value !== null ? (float) $order->discount_value : null,
            'discount_reason' => $order->discount_reason,
            'discount' => (float) $order->discount,
        ];
    }
}
