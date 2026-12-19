<?php

declare(strict_types=1);

namespace App\Modules\Delivery\Telephony\Services;

use App\Modules\Delivery\Customers\Models\Customer;
use App\Modules\Delivery\Telephony\Events\IncomingCall;
use App\Modules\Delivery\Telephony\Models\CallLog;
use App\Modules\Delivery\Telephony\Models\TelephonyDevice;
use App\Shared\Support\Phone\PhoneNormalizer;
use Throwable;

class IncomingCallService
{
    /**
     * Record a call reported by a branch device and push it to the branch's cashier screens.
     */
    public function receive(TelephonyDevice $device, string $phone): CallLog
    {
        $normalized = (string) PhoneNormalizer::normalize($phone);

        $customer = Customer::query()
            ->forTenant((int) $device->tenant_id)
            ->with('addresses.district')
            ->where('phone', $normalized)
            ->first();

        $call = CallLog::create([
            'tenant_id' => $device->tenant_id,
            'branch_id' => $device->branch_id,
            'telephony_device_id' => $device->id,
            'customer_id' => $customer?->id,
            'phone' => $normalized,
            'source' => $device->source,
        ]);

        $call->setRelation('customer', $customer);

        $device->forceFill(['last_seen_at' => now()])->save();

        try {
            IncomingCall::dispatch($call);
        } catch (Throwable $e) {
            // Cashier screens fall back to polling the call log when no WebSocket server is reachable.
            report($e);
        }

        return $call;
    }
}
