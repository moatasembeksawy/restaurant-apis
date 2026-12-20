<?php

declare(strict_types=1);

namespace App\Modules\POS\Billing\Services;

use App\Models\User;
use App\Modules\Delivery\Customers\Models\Customer;
use App\Modules\Delivery\Customers\Services\CustomerService;
use App\Modules\Delivery\WhatsApp\Jobs\SendWhatsAppNotificationJob;
use App\Modules\Intelligence\Loyalty\Services\LoyaltyService;
use App\Modules\Inventory\Stock\Services\StockService;
use App\Modules\POS\Billing\Models\Invoice;
use App\Modules\POS\Billing\Models\Payment;
use App\Modules\POS\Billing\Models\PaymentRefund;
use App\Modules\POS\Billing\Models\PaymentSplit;
use App\Modules\POS\Offers\Models\OfferRedemption;
use App\Modules\POS\Offers\Models\OrderAdjustment;
use App\Modules\POS\Orders\Models\Order;
use App\Modules\POS\Orders\Services\OrderUpdateService;
use App\Modules\POS\Tables\Models\FloorTable;
use App\Modules\Tenant\Models\Tenant;
use App\Modules\Tenant\Staff\Services\StaffShiftService;
use App\Shared\Support\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class PaymentSettlementService
{
    public function __construct(
        private readonly StockService $stock,
        private readonly LoyaltyService $loyalty,
        private readonly CustomerService $customers,
        private readonly StaffShiftService $shifts,
        private readonly ETAService $eta,
        private readonly OrderUpdateService $orders,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     * @return array{payment: Payment, invoice: Invoice, change_due: ?float}
     */
    public function settle(Order $order, array $validated, User $cashier): array
    {
        if ($order->status === 'paid') {
            throw new InvalidArgumentException('This order has already been paid.');
        }

        if (! in_array($order->status, ['active', 'cooking', 'ready', 'completed'], true)) {
            throw new InvalidArgumentException('Order must be active or completed before payment.');
        }

        $result = DB::transaction(function () use ($order, $validated, $cashier): array {
            /** @var Tenant $tenant */
            $tenant = app('tenant');

            $order = $this->orders->applyDeliveryAtPayment($order, $validated);

            if (! empty($validated['discount_type']) && isset($validated['discount_value'])) {
                if (! $cashier->hasPermissionTo('payments.discount', 'web')) {
                    throw new InvalidArgumentException('You do not have permission to apply a payment discount.');
                }

                $subtotal = (float) $order->subtotal;
                $existing = (float) $order->adjustments()
                    ->where('source', '!=', OrderAdjustment::SOURCE_MANUAL)
                    ->sum('amount');
                $computed = $validated['discount_type'] === 'percentage'
                    ? round($subtotal * ((float) $validated['discount_value'] / 100), 2)
                    : round((float) $validated['discount_value'], 2);
                $remaining = max(0.0, round($subtotal - $existing, 2));
                $discount = min(max(0.0, $computed), $remaining);

                $order->adjustments()->where('source', OrderAdjustment::SOURCE_MANUAL)->delete();
                $order->adjustments()->create([
                    'source' => OrderAdjustment::SOURCE_MANUAL,
                    'offer_id' => null,
                    'amount' => $discount,
                    'label' => $validated['discount_reason'] ?? 'Manual discount',
                ]);
                $order->recalculateTotals();
                $order->refresh();
            }

            $loyaltyRedemption = null;

            if (
                ! empty($validated['loyalty_points'])
                && $tenant->hasFeature('loyalty')
                && $order->customer_id
            ) {
                $loyaltyRedemption = $this->loyalty->redeemForOrder(
                    $order,
                    (int) $validated['loyalty_points'],
                );
                $order->refresh();
            }

            $method = Payment::canonicalizeMethod((string) $validated['method']);
            $amount = (float) $validated['amount'];

            if ($method === 'split') {
                $validated['splits'] = $this->canonicalizeSplits($validated['splits'] ?? []);
                $this->validateSplitPayment($validated['splits'], $order);
                $amount = collect($validated['splits'])->sum(fn ($s) => (float) $s['amount']);
            }

            if (round($amount, 2) !== round((float) $order->total, 2)) {
                throw new InvalidArgumentException(
                    'Payment amount must equal order total of '.number_format((float) $order->total, 2).'.',
                );
            }

            $changeDue = null;
            if ($method === 'cash' && isset($validated['cash_tendered'])) {
                $changeDue = max(0, (float) $validated['cash_tendered'] - $amount);
            }

            $staffShiftId = null;

            if ($tenant->hasFeature('staff_shifts')) {
                $staffShiftId = $this->shifts->resolveShiftForPayment($cashier)->id;
            }

            $payment = Payment::create([
                'method' => $method,
                'amount' => $amount,
                'cash_tendered' => $validated['cash_tendered'] ?? null,
                'change_due' => $changeDue,
                'discount_type' => $validated['discount_type'] ?? null,
                'discount_value' => $validated['discount_value'] ?? null,
                'discount_reason' => $validated['discount_reason'] ?? null,
                'reference' => $validated['reference'] ?? null,
                'client_payment_id' => $validated['client_payment_id'] ?? null,
                'order_id' => $order->id,
                'cashier_id' => $cashier->id,
                'staff_shift_id' => $staffShiftId,
            ]);

            if ($method === 'split') {
                foreach ($validated['splits'] as $split) {
                    PaymentSplit::create([
                        'payment_id' => $payment->id,
                        'method' => $split['method'],
                        'amount' => $split['amount'],
                        'reference' => $split['reference'] ?? null,
                    ]);
                }
            }

            $order->update(['status' => 'paid']);

            $this->recordOfferRedemptions($order);

            FloorTable::releaseIfVacant(
                $order->floor_table_id !== null ? (int) $order->floor_table_id : null,
            );

            $invoice = Invoice::create([
                'tenant_id' => $tenant->id,
                'payment_id' => $payment->id,
                'eta_status' => 'pending',
            ]);

            if ($tenant->hasFeature('inventory')) {
                $this->stock->deductForOrder($order->load('items'));
            }

            if ($tenant->hasFeature('loyalty') && $order->customer_id) {
                $this->loyalty->accrueForOrder($order);
            }

            if ($order->customer_id) {
                $customer = Customer::query()->find($order->customer_id);
                if ($customer) {
                    $this->customers->recordPayment($customer, $order->fresh());
                }
            }

            if (
                $tenant->hasFeature('whatsapp_ordering')
                && $order->customer_id
                && $tenant->whatsapp_phone_number_id
            ) {
                SendWhatsAppNotificationJob::dispatch($order->fresh(['customer']), 'receipt', $payment->id);
            }

            AuditLogger::log('payment.settled', $order, [
                'payment_id' => $payment->id,
                'staff_shift_id' => $staffShiftId,
                'method' => $payment->method,
                'amount' => $payment->amount,
                'discount' => $order->discount,
                'loyalty_points_redeemed' => $loyaltyRedemption['points_redeemed'] ?? null,
                'split_count' => $method === 'split' ? count($validated['splits']) : null,
            ]);

            return [
                'payment' => $payment->load(['invoice', 'splits']),
                'invoice' => $invoice,
                'change_due' => $changeDue,
                'loyalty_redemption' => $loyaltyRedemption ? [
                    'points_redeemed' => $loyaltyRedemption['points_redeemed'],
                    'discount_egp' => $loyaltyRedemption['discount_egp'],
                    'balance' => $loyaltyRedemption['balance'],
                ] : null,
            ];
        });

        $invoice = $this->eta->queueSubmission($result['invoice'], app('tenant'));
        $result['invoice'] = $invoice;
        $result['payment']->setRelation('invoice', $invoice);

        return $result;
    }

    /**
     * @param  list<array<string, mixed>>  $splits
     * @return list<array<string, mixed>>
     */
    private function canonicalizeSplits(array $splits): array
    {
        return array_map(static function (array $split): array {
            if (isset($split['method']) && is_string($split['method'])) {
                $split['method'] = Payment::canonicalizeMethod($split['method']);
            }

            return $split;
        }, $splits);
    }

    private function recordOfferRedemptions(Order $order): void
    {
        $offerAdjustments = $order->adjustments()
            ->whereIn('source', [OrderAdjustment::SOURCE_OFFER, OrderAdjustment::SOURCE_COUPON])
            ->whereNotNull('offer_id')
            ->get();

        foreach ($offerAdjustments as $adjustment) {
            OfferRedemption::query()->firstOrCreate(
                [
                    'offer_id' => $adjustment->offer_id,
                    'order_id' => $order->id,
                ],
                [
                    'customer_id' => $order->customer_id,
                    'amount' => $adjustment->amount,
                ],
            );
        }
    }

    /**
     * @param  list<array<string, mixed>>  $splits
     */
    private function validateSplitPayment(array $splits, Order $order): void
    {
        if (count($splits) < 2) {
            throw new InvalidArgumentException('Split payment requires at least two payment methods.');
        }

        $total = 0.0;

        foreach ($splits as $split) {
            if (empty($split['method']) || ! isset($split['amount'])) {
                throw new InvalidArgumentException('Each split must include method and amount.');
            }

            if ((float) $split['amount'] <= 0) {
                throw new InvalidArgumentException('Each split amount must be greater than zero.');
            }

            $total += (float) $split['amount'];
        }

        if (round($total, 2) !== round((float) $order->total, 2)) {
            throw new InvalidArgumentException('Split amounts must sum to the order total.');
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array{refund: PaymentRefund, payment: Payment, order: Order}
     */
    public function refund(Order $order, array $validated, User $refundedBy): array
    {
        $payment = $order->payment;

        if (! $payment) {
            throw new InvalidArgumentException('No payment found for this order.');
        }

        if ($payment->isRefunded() || $order->status === 'refunded') {
            throw new InvalidArgumentException('This payment has already been refunded.');
        }

        if ($order->status !== 'paid') {
            throw new InvalidArgumentException('Only paid orders can be refunded.');
        }

        return DB::transaction(function () use ($order, $payment, $validated, $refundedBy): array {
            /** @var Tenant $tenant */
            $tenant = app('tenant');

            $refundShiftId = $tenant->hasFeature('staff_shifts')
                ? $payment->staff_shift_id
                : null;

            $refund = PaymentRefund::create([
                'tenant_id' => $tenant->id,
                'payment_id' => $payment->id,
                'order_id' => $order->id,
                'refunded_by' => $refundedBy->id,
                'staff_shift_id' => $refundShiftId,
                'amount' => $payment->amount,
                'reason' => $validated['reason'] ?? null,
            ]);

            $payment->update(['refunded_at' => now()]);
            $order->update(['status' => 'refunded']);

            FloorTable::releaseIfVacant(
                $order->floor_table_id !== null ? (int) $order->floor_table_id : null,
            );

            $invoice = $payment->invoice()->first();

            if ($invoice) {
                $invoice->update(['eta_status' => 'voided']);
            }

            if ($tenant->hasFeature('inventory')) {
                $this->stock->recordRefundAsWaste($order->load('items'), $refundedBy);
            }

            if ($tenant->hasFeature('loyalty') && $order->customer_id) {
                $this->loyalty->reverseForOrder($order);
            }

            if ($order->customer_id) {
                $customer = Customer::query()->find($order->customer_id);

                if ($customer) {
                    $this->customers->reversePayment($customer, $order);
                }
            }

            AuditLogger::log('payment.refunded', $order, [
                'payment_id' => $payment->id,
                'refund_id' => $refund->id,
                'amount' => $refund->amount,
                'reason' => $refund->reason,
                'refunded_by' => $refundedBy->id,
            ]);

            return [
                'refund' => $refund,
                'payment' => $payment->fresh(['invoice', 'refund']),
                'order' => $order->fresh(),
            ];
        });
    }
}
