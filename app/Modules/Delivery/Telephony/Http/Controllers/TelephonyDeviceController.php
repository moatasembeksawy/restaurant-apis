<?php

declare(strict_types=1);

namespace App\Modules\Delivery\Telephony\Http\Controllers;

use App\Models\User;
use App\Modules\Delivery\Telephony\Http\Requests\IndexTelephonyDeviceRequest;
use App\Modules\Delivery\Telephony\Http\Requests\StoreTelephonyDeviceRequest;
use App\Modules\Delivery\Telephony\Http\Resources\TelephonyDeviceResource;
use App\Modules\Delivery\Telephony\Models\TelephonyDevice;
use App\Shared\Support\Authorization\BranchAccess;
use App\Shared\Support\Http\Resources\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;

/**
 * @group Telephony
 */
class TelephonyDeviceController extends Controller
{
    public function index(IndexTelephonyDeviceRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $devices = BranchAccess::constrain(TelephonyDevice::query(), $user, $request->validated('branch_id'))
            ->orderBy('branch_id')
            ->orderBy('name')
            ->get();

        return ApiResponse::success(TelephonyDeviceResource::collection($devices));
    }

    /**
     * Register a caller-ID device
     *
     * Returns a branch-scoped token for the device. The token is shown only once.
     */
    public function store(StoreTelephonyDeviceRequest $request): JsonResponse
    {
        $token = TelephonyDevice::newToken();

        $device = TelephonyDevice::create([
            ...$request->validated(),
            'token_hash' => TelephonyDevice::hashToken($token),
        ]);

        return ApiResponse::created([
            ...(new TelephonyDeviceResource($device))->resolve($request),
            'token' => $token,
            'incoming_call_url' => url('/api/v1/telephony/incoming-call'),
        ], 'Caller-ID device registered. Store the token on the device; it is shown only once.');
    }

    public function destroy(TelephonyDevice $device): JsonResponse
    {
        $device->delete();

        return ApiResponse::success(null, 'Caller-ID device removed.');
    }
}
