<?php

declare(strict_types=1);

namespace App\Modules\Delivery\Telephony\Http\Controllers;

use App\Modules\Delivery\Telephony\Http\Requests\StoreIncomingCallRequest;
use App\Modules\Delivery\Telephony\Http\Resources\CallLogResource;
use App\Modules\Delivery\Telephony\Models\TelephonyDevice;
use App\Modules\Delivery\Telephony\Services\IncomingCallService;
use App\Shared\Support\Http\Resources\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;

/**
 * @group Telephony
 */
class IncomingCallController extends Controller
{
    public function __construct(private readonly IncomingCallService $calls) {}

    /**
     * Report an incoming call
     *
     * Called by a caller-ID device (Android forwarder, landline caller-ID box, or VoIP webhook)
     * the moment the phone rings. The call is logged and broadcast as `call.incoming`
     * on the private `branch.{branchId}` channel so the cashier screen can prefill the order form.
     *
     * Authenticate with the device token as `Authorization: Bearer <token>` or `X-Telephony-Token`.
     *
     * @unauthenticated
     */
    public function store(StoreIncomingCallRequest $request): JsonResponse
    {
        /** @var TelephonyDevice $device */
        $device = $request->attributes->get('telephony_device');

        $call = $this->calls->receive($device, $request->string('phone')->toString());

        return ApiResponse::created(new CallLogResource($call), 'Call received.');
    }
}
